<?php

declare(strict_types=1);

namespace Kanboard\Plugin\FeatureSync\Model;

use InvalidArgumentException;
use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Core\Base;

/** McpServer has already authenticated a named token. These callbacks are not JSON-RPC methods. */
final class McpSync extends Base
{
    private const MAX_TARGETS = 20;
    private const MAX_NAMES = 20;
    private const MAX_NAME_LENGTH = 200;

    public function compareProjects(array $args): array
    {
        $mode = $args['mode'] ?? 'add_missing';
        [$source, $targets, $features] = $this->selection($args, $mode);
        $diffs = $this->featureSyncModel->diff($source, $targets, $features, $mode);
        $kept = $this->featureSyncModel->getColumnRisks($diffs);

        $result = ['mode' => $mode, 'source' => $this->summary($source), 'targets' => []];
        foreach ($diffs as $target => $featureDiffs) {
            $row = $this->summary($target) + ['features' => []];
            foreach ($featureDiffs as $feature => $diff) {
                $row['features'][$feature] = $this->names($feature, $diff);
            }
            if ($mode === 'replace') {
                $columns = $kept[$target] ?? [];
                $row['kept_columns'] = [];
                foreach (array_slice($columns, 0, self::MAX_NAMES) as $column) {
                    $row['kept_columns'][] = ['title' => $this->shorten($column['column']['title']), 'tasks' => $column['task_count']];
                }
                $row['kept_columns_count'] = count($columns);
            }
            $result['targets'][] = $row;
        }
        if ($mode === 'replace') {
            // Core's absolute links fall back to http://localhost/ when no application URL is set.
            $absolute = (string) $this->configModel->get('application_url') !== '';
            $result['settings_url'] = $this->helper->url->to('FeatureSyncController', 'index', ['plugin' => 'FeatureSync'], '', $absolute);
        }

        return $result;
    }

    /** Adds what is missing. Replace needs a person: there is no mode argument, and one that is passed is ignored. */
    public function copyMissing(array $args): array
    {
        [$source, $targets, $features] = $this->selection($args, 'add_missing');

        $result = ['source' => $this->summary($source), 'targets' => []];
        foreach ($this->featureSyncModel->apply($source, $targets, $features, 'add_missing') as $target => $report) {
            $errors = array_filter($report['features'], is_string(...));
            $row = $this->summary($target) + [
                'status' => $report['status'],
                'added' => array_diff_key($report['features'], $errors),
                'actions_skipped' => $report['actions_skipped'],
            ];
            if ($errors !== []) {
                $row['errors'] = $errors;
            }
            $result['targets'][] = $row;
        }

        return $result;
    }

    /** @return array{int, list<int>, list<string>} */
    private function selection(array $args, string $mode): array
    {
        if (! $this->userSession->isAdmin()) {
            throw new AccessDeniedException();
        }
        if (count($args['target_project_ids']) > self::MAX_TARGETS) {
            throw new InvalidArgumentException('Use at most '.self::MAX_TARGETS.' target projects per call.');
        }
        $targets = array_values(array_unique($args['target_project_ids']));
        $features = array_values(array_unique($args['features']));
        $this->featureSyncModel->validateSelection($args['source_project_id'], $targets, $features, $mode);

        return [$args['source_project_id'], $targets, $features];
    }

    /** Names only. An action's parameters can hold addresses and text, so they are never returned. */
    private function names(string $feature, array $diff): array
    {
        $replace = $diff['mode'] === 'replace';
        $lists = ['add' => $replace ? $diff['replace_add'] : $diff['add'], 'skip' => $diff['skip']];
        if ($replace) {
            $lists['remove'] = $diff['replace_remove'];
        }

        $result = ['truncated' => max(array_map(count(...), $lists)) > self::MAX_NAMES];
        foreach ($lists as $list => $items) {
            $result[$list.'_count'] = count($items);
            $result[$list] = array_map(
                fn (array $item): string => $this->shorten($this->featureSyncModel->getItemKey($feature, $item)),
                array_slice($items, 0, self::MAX_NAMES)
            );
        }

        return $result;
    }

    /** @return array{id: int, name: string} */
    private function summary(int $projectId): array
    {
        return ['id' => $projectId, 'name' => $this->shorten($this->projectModel->getById($projectId)['name'])];
    }

    private function shorten(string $text): string
    {
        return mb_substr($text, 0, self::MAX_NAME_LENGTH);
    }
}
