<?php

require_once 'tests/units/Base.php';

use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\FeatureSync\Model\FeatureSyncModel;
use Kanboard\Plugin\FeatureSync\Plugin;
use KanboardTests\units\Base;

class McpTest extends Base
{
    private const TABLES = ['projects', 'actions', 'action_has_params', 'tags', 'columns', 'project_has_categories', 'swimlanes', 'settings'];
    private const FEATURES = ['actions', 'tags', 'columns', 'categories', 'swimlanes'];

    private Plugin $plugin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->plugin = new Plugin($this->container);
        $this->plugin->initialize();
        $this->signIn(Role::APP_ADMIN);
    }

    // ── Manifest ─────────────────────────────────────────────────────────────

    /** Catches a renamed handler, a stale version and text over the contract's client limits. */
    public function testManifestFollowsTheContract(): void
    {
        $manifest = $this->manifest();
        $plugin = json_decode(file_get_contents(__DIR__.'/../plugin.json'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('FeatureSync', $manifest['plugin']);
        $this->assertSame($plugin['version'], $manifest['version']);
        $this->assertSame($plugin['version'], $this->plugin->getPluginVersion());
        $this->assertSame('0.7.0', array_column($plugin['recommends'], 'min_version', 'plugin')['McpServer'] ?? null);
        $this->assertNotContains('McpServer', array_column($plugin['requires'] ?? [], 'plugin'));

        $handlers = $this->plugin->getMcpHandlers();
        $used = [];
        foreach ($manifest['tools'] as $tool) {
            $name = $tool['name'];
            $this->assertMatchesRegularExpression('/^featuresync_[a-z]+$/D', $name);
            $this->assertLessThanOrEqual(32, strlen($name));
            $this->assertMatchesRegularExpression('/^[A-Z][A-Za-z ]+$/D', $tool['title']);
            $this->assertLessThanOrEqual(64, strlen($tool['title']));
            $this->assertSame(['admin'], $tool['profiles'], $name);

            $length = strlen($tool['description']);
            $this->assertGreaterThanOrEqual(200, $length, $name);
            $this->assertLessThanOrEqual(600, $length, $name);
            $this->assertLessThan(250, strpos($tool['description'], '. '), $name);
            $sentences = preg_split('/(?<=\.) (?=[A-Z])/', $tool['description']);
            $this->assertGreaterThanOrEqual(2, count($sentences), $name);
            $this->assertLessThanOrEqual(5, count($sentences), $name);
            $this->assertStringContainsString('Feature Sync', $tool['description']);

            $this->assertLessThanOrEqual(8, count($tool['actions']));
            foreach ($tool['actions'] as $action) {
                $this->assertInstanceOf(Closure::class, $handlers[$action['handler']] ?? null, $action['handler']);
                $this->assertStringContainsStringIgnoringCase(str_replace('_', ' ', $action['name']), $tool['description']);
                $used[] = $action['handler'];
                foreach ([...$action['params']['required'], ...$action['params']['optional']] as $argument) {
                    $this->assertArrayHasKey($argument, $tool['argumentSchemas']);
                }
            }
            foreach ($tool['argumentSchemas'] as $argument => $schema) {
                $this->assertLessThanOrEqual(160, strlen($schema['description'] ?? ''), $argument);
            }
            $this->assertLessThan(4000, strlen(json_encode($tool['argumentSchemas'])), $name);
        }
        $this->assertEqualsCanonicalizing(array_keys($handlers), $used);
    }

    /** Catches a copy tool that read-only tokens could call, and a preview they could not. */
    public function testOnlyPreviewIsOpenToReadTokens(): void
    {
        $tools = array_column($this->manifest()['tools'], null, 'name');
        $this->assertTrue($tools['featuresync_preview']['annotations']['readOnlyHint']);
        $this->assertTrue($tools['featuresync_preview']['readTokens']);
        $this->assertFalse($tools['featuresync_copy']['annotations']['readOnlyHint']);
        $this->assertArrayNotHasKey('readTokens', $tools['featuresync_copy']);
        $this->assertArrayNotHasKey('mode', $tools['featuresync_copy']['argumentSchemas']);
    }

    // ── Permission ───────────────────────────────────────────────────────────

    public static function denied(): array
    {
        $cases = [];
        foreach (['compareProjects', 'copyMissing'] as $handler) {
            foreach (['signed out' => null, 'user' => Role::APP_USER, 'manager' => Role::APP_MANAGER] as $label => $role) {
                $cases["$handler, $label"] = [$handler, $role];
            }
        }

        return $cases;
    }

    /**
     * Catches a missing admin check, and one that accepts managers.
     *
     * @dataProvider denied
     */
    public function testOnlyAnAdminMayCall(string $handler, ?string $role): void
    {
        [$source, $target] = [$this->source(), $this->project('Target')];
        $before = $this->snapshot();
        $this->signIn($role);

        try {
            $this->call($handler, $source, [$target]);
            $this->fail('The call was allowed');
        } catch (AccessDeniedException) {
            $this->assertSame($before, $this->snapshot());
        }
    }

    // ── Arguments ────────────────────────────────────────────────────────────

    public static function refused(): array
    {
        $selections = [
            'unknown source' => [['source_project_id' => 999]],
            'zero source' => [['source_project_id' => 0]],
            'one unknown target' => [['target_project_ids' => ['target', 999]]],
            'a negative target' => [['target_project_ids' => ['target', -1]]],
            'the source as a target' => [['target_project_ids' => ['target', 'source']]],
            'no targets' => [['target_project_ids' => []]],
            '21 targets' => [['target_project_ids' => array_fill(0, 21, 'target')]],
            'no features' => [['features' => []]],
            'an unknown feature' => [['features' => ['tags', 'users']]],
        ];
        $cases = [];
        foreach ($selections as $label => [$change]) {
            $cases["compare, $label"] = ['compareProjects', $change];
            $cases["copy, $label"] = ['copyMissing', $change];
        }

        return $cases + ['compare, a bad mode' => ['compareProjects', ['mode' => 'merge']]];
    }

    /**
     * Catches the form's silent clean-up (dropping bad ids, features and modes) and a check that runs after the first write.
     *
     * @dataProvider refused
     */
    public function testBadArgumentsAreRefusedBeforeAnyWrite(string $handler, array $change): void
    {
        $ids = ['source' => $this->source(), 'target' => $this->project('Target')];
        if (isset($change['target_project_ids'])) {
            $change['target_project_ids'] = array_map(static fn ($id) => $ids[$id] ?? $id, $change['target_project_ids']);
        }
        $before = $this->snapshot();

        try {
            $this->call($handler, $ids['source'], [$ids['target']], self::FEATURES, $change);
            $this->fail('The call was accepted');
        } catch (InvalidArgumentException) {
            $this->assertSame($before, $this->snapshot());
        }
    }

    // ── compare ──────────────────────────────────────────────────────────────

    /** Catches a write in the preview, an uncapped list and leaked action parameters. */
    public function testCompareWritesNothingCapsNamesAndHidesActionParameters(): void
    {
        $source = $this->source();
        $target = $this->project('Target');
        for ($i = 1; $i <= 24; $i++) {
            $this->container['tagModel']->create($source, sprintf('tag %02d', $i));
        }
        $this->action($source, '\Kanboard\Action\TaskEmail', ['subject' => 'private-subject', 'user_id' => 0]);
        $before = $this->snapshot();

        $result = $this->call('compareProjects', $source, [$target]);

        $this->assertSame($before, $this->snapshot());
        $this->assertSame('add_missing', $result['mode']);
        $this->assertSame(['id' => $source, 'name' => 'Source'], $result['source']);
        $this->assertSame([$target], array_column($result['targets'], 'id'));
        $tags = $result['targets'][0]['features']['tags'];
        $this->assertSame(25, $tags['add_count']);
        $this->assertCount(20, $tags['add']);
        $this->assertTrue($tags['truncated']);
        $this->assertFalse($result['targets'][0]['features']['categories']['truncated']);
        $this->assertContains('task.close::\Kanboard\Action\TaskEmail', $result['targets'][0]['features']['actions']['add']);
        $this->assertStringNotContainsString('private-subject', json_encode($result));
        $this->assertArrayNotHasKey('settings_url', $result);
    }

    /** Catches replace results without the kept columns or the link a person needs. */
    public function testComparingReplaceReportsKeptColumnsAndTheSettingsLink(): void
    {
        $source = $this->source();
        $target = $this->project('Target');
        $column = $this->container['columnModel']->create($target, 'Shipped');
        $task = $this->container['taskCreationModel']->create(['title' => 'done', 'project_id' => $target, 'column_id' => $column]);
        $this->container['taskStatusModel']->close($task);
        $this->applicationUrl('https://kanboard.example/');
        $before = $this->snapshot();

        $result = $this->call('compareProjects', $source, [$target], ['columns'], ['mode' => 'replace']);

        $this->assertSame($before, $this->snapshot());
        $row = $result['targets'][0];
        $this->assertSame([['title' => 'Shipped', 'tasks' => 1]], $row['kept_columns']);
        $this->assertNotContains('Shipped', $row['features']['columns']['remove']);
        $this->assertSame(4, $row['features']['columns']['remove_count']);
        $this->assertStringStartsWith('https://kanboard.example/', $result['settings_url']);
        $this->assertStringContainsString('FeatureSyncController', $result['settings_url']);
    }

    /** Core falls back to http://localhost/, which would send a person to the wrong host. */
    public function testSettingsLinkIsRelativeWithoutAnApplicationUrl(): void
    {
        $this->applicationUrl('');
        $result = $this->call('compareProjects', $this->source(), [$this->project('Target')], ['tags'], ['mode' => 'replace']);
        $this->assertStringNotContainsString('localhost', $result['settings_url']);
    }

    // ── add_missing ──────────────────────────────────────────────────────────

    /** Catches a preview and a copy that disagree, and a second run that adds duplicates. */
    public function testCopyAddsWhatCompareCountedAndASecondRunAddsNothing(): void
    {
        $source = $this->source();
        $targets = [$this->project('One'), $this->project('Two')];

        $compared = $this->call('compareProjects', $source, $targets);
        $copied = $this->call('copyMissing', $source, $targets);
        foreach ($targets as $i => $target) {
            $expected = array_map(static fn (array $feature): int => $feature['add_count'], $compared['targets'][$i]['features']);
            $this->assertGreaterThan(0, min($expected));
            $this->assertSame($target, $copied['targets'][$i]['id']);
            $this->assertSame('ok', $copied['targets'][$i]['status']);
            $this->assertEquals($expected, $copied['targets'][$i]['added']);
            $this->assertSame(0, $copied['targets'][$i]['actions_skipped']);
        }

        $before = $this->snapshot();
        $again = $this->call('copyMissing', $source, $targets);
        $this->assertSame(0, array_sum(array_merge(...array_map(static fn (array $row): array => array_values($row['added']), $again['targets']))));
        $this->assertSame($before, $this->snapshot());
    }

    /** Catches features running in the order given: "actions" comes first here, before the column its parameter needs. */
    public function testAnActionThatNeedsACopiedColumnIsCopied(): void
    {
        $source = $this->project('Source');
        $target = $this->project('Target');
        $column = $this->container['columnModel']->create($source, 'Review');
        $this->action($source, '\Kanboard\Action\TaskAssignColorColumn', ['column_id' => $column, 'color_id' => 'red']);

        $row = $this->call('copyMissing', $source, [$target], ['actions', 'columns'])['targets'][0];

        $this->assertEquals(['actions' => 1, 'columns' => 1], $row['added']);
        $this->assertSame(0, $row['actions_skipped']);
        $copied = $this->container['actionModel']->getAllByProject($target);
        $this->assertSame(
            $this->container['columnModel']->getColumnIdByTitle($target, 'Review'),
            (int) $copied[0]['params']['column_id']
        );
    }

    /** Catches an action that cannot be copied going unreported. */
    public function testAnActionThatCannotBeResolvedIsCountedAsSkipped(): void
    {
        $source = $this->project('Source');
        $target = $this->project('Target');
        $column = $this->container['columnModel']->create($source, 'Review');
        $this->action($source, '\Kanboard\Action\TaskAssignColorColumn', ['column_id' => $column, 'color_id' => 'red']);

        $row = $this->call('copyMissing', $source, [$target], ['actions'])['targets'][0];

        $this->assertSame(['actions' => 0], $row['added']);
        $this->assertSame(1, $row['actions_skipped']);
        $this->assertSame([], $this->container['actionModel']->getAllByProject($target));
    }

    /** Catches `catch (\Exception)`, which misses an Error, and raw SQL text reaching the caller. */
    public function testOneFailingTargetDoesNotStopTheOthersOrLeakItsError(): void
    {
        $source = $this->source();
        [$bad, $good] = [$this->project('Bad'), $this->project('Good')];
        unset($this->container['featureSyncModel']);
        $this->container['featureSyncModel'] = new class($this->container, $bad) extends FeatureSyncModel {
            public function __construct($container, private int $bad)
            {
                parent::__construct($container);
            }

            public function copyFeature($feature, $src, $dst, $mode = 'add_missing')
            {
                if ($dst === $this->bad && $feature === 'tags') {
                    throw new \Error('SQLSTATE[HY000] secret table');
                }
                return parent::copyFeature($feature, $src, $dst, $mode);
            }
        };

        $result = $this->call('copyMissing', $source, [$bad, $good], ['tags', 'categories']);

        $this->assertSame(['partial', 'ok'], array_column($result['targets'], 'status'));
        $this->assertSame(['tags' => 'could not copy'], $result['targets'][0]['errors']);
        $this->assertSame(['categories' => 1], $result['targets'][0]['added']);
        $this->assertArrayNotHasKey('errors', $result['targets'][1]);
        $this->assertSame(['tags' => 1, 'categories' => 1], $result['targets'][1]['added']);
        $this->assertStringNotContainsString('SQLSTATE', json_encode($result));
    }

    /** Catches a handler that honours a smuggled mode: the target's own tag must stay. */
    public function testCopyIgnoresAReplaceMode(): void
    {
        $source = $this->source();
        $target = $this->project('Target');
        $this->container['tagModel']->create($target, 'keep me');

        $this->call('copyMissing', $source, [$target], ['tags'], ['mode' => 'replace', 'sync_mode' => 'replace']);

        $this->assertEqualsCanonicalizing(
            ['keep me', 'source tag'],
            array_column($this->container['tagModel']->getAllByProject($target), 'name')
        );
    }

    /** MariaDB treats "bug" and "Bug" as one name and refuses the insert. Catches counting an insert that failed. */
    public function testAddedCountsMatchTheRowsWritten(): void
    {
        $source = $this->project('Source');
        $target = $this->project('Target');
        foreach ([[$source, 'bug'], [$target, 'Bug']] as [$project, $name]) {
            $this->container['tagModel']->create($project, $name);
            $this->container['columnModel']->create($project, $name);
            $this->container['categoryModel']->create(['project_id' => $project, 'name' => $name]);
            $this->container['swimlaneModel']->create($project, $name);
        }
        $count = fn (): array => array_map(
            fn (string $feature): int => count($this->container['featureSyncModel']->getFeatureItems($feature, $target)),
            array_combine($features = ['tags', 'columns', 'categories', 'swimlanes'], $features)
        );
        $before = $count();

        $added = $this->call('copyMissing', $source, [$target], array_keys($before))['targets'][0]['added'];

        $written = [];
        foreach ($count() as $feature => $after) {
            $written[$feature] = $after - $before[$feature];
        }
        $this->assertSame($written, $added);
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    private function signIn(?string $role): void
    {
        session_set('user', $role === null ? [] : ['id' => 1, 'username' => 'someone', 'role' => $role]);
    }

    private function manifest(): array
    {
        return json_decode(file_get_contents(__DIR__.'/../mcp-tools.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    private function call(string $handler, int $source, array $targets, array $features = self::FEATURES, array $change = []): array
    {
        return $this->plugin->getMcpHandlers()[$handler]($change + [
            'source_project_id' => $source,
            'target_project_ids' => $targets,
            'features' => $features,
        ]);
    }

    private function project(string $name): int
    {
        return $this->container['projectModel']->create(['name' => $name]);
    }

    /** A source with at least one item of every feature that a new project lacks. */
    private function source(): int
    {
        $id = $this->project('Source');
        $this->container['tagModel']->create($id, 'source tag');
        $this->container['columnModel']->create($id, 'Review');
        $this->container['categoryModel']->create(['project_id' => $id, 'name' => 'source category']);
        $this->container['swimlaneModel']->create($id, 'source lane');
        $this->action($id, '\Kanboard\Action\TaskClose', []);

        return $id;
    }

    private function action(int $project, string $name, array $params): void
    {
        $this->assertNotFalse($this->container['actionModel']->create([
            'project_id' => $project, 'event_name' => 'task.close', 'action_name' => $name, 'params' => $params,
        ]));
    }

    private function applicationUrl(string $url): void
    {
        $this->container['configModel']->save(['application_url' => $url]);
        $this->container['memoryCache']->flush();
    }

    private function snapshot(): string
    {
        $rows = [];
        foreach (self::TABLES as $table) {
            $rows[$table] = $this->container['db']->table($table)->findAll();
        }

        return json_encode($rows);
    }
}
