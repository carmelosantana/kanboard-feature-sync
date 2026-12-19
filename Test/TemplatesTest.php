<?php

require_once 'tests/units/Base.php';

use Kanboard\Core\Http\Request;
use KanboardTests\units\Base;

class TemplatesTest extends Base
{
    public function testIndexRowsCarryDescriptionsAndWidths(): void
    {
        $xpath = $this->render('index', [
            'projects' => [1 => 'Source', 2 => 'Target'],
            'sourceProjectId' => 1,
            'featureList' => ['tags' => 'Tags'],
            'selectedFeatures' => ['tags'],
            'syncMode' => 'replace',
            'targetProjects' => [2 => 'Target'],
            'targetProjectIds' => [2],
        ]);
        $rows = '//*[@data-slot="setting"]';

        $this->assertSame(4, $xpath->query($rows)->length);
        foreach ([
            'source_project_id' => 'md',
            'features[]' => 'full',
            'sync_mode' => 'full',
            'target_project_ids[]' => 'full',
        ] as $name => $width) {
            $row = $rows.'[@data-width="'.$width.'" and .//*[@name="'.$name.'"]]';
            $this->assertSame(1, $xpath->query($row)->length, $name);
            $this->assertSame(1, $xpath->query(
                $row.'//*[@data-part="desc" and contains(concat(" ", normalize-space(@class), " "), " form-help ") and normalize-space()]'
            )->length, $name);
        }

        $this->assertSame(0, $xpath->query('//*[@data-slot="settings-page" or @data-slot="save-bar" or @data-settings-form]')->length);
        $this->assertSame(1, $xpath->query('//label[@for="fs-source-project"]')->length);
    }

    public function testNoLeftoverDevText(): void
    {
        $templates = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(__DIR__.'/../Template', FilesystemIterator::SKIP_DOTS)
        );
        foreach ($templates as $template) {
            if ($template->getExtension() === 'php') {
                $this->assertStringNotContainsString('Coming in task-05', file_get_contents($template->getPathname()));
            }
        }
    }

    public function testPreviewAsksForThePhraseOnlyInReplaceMode(): void
    {
        $values = [
            'sourceProjectName' => 'Source',
            'sourceProjectId' => 1,
            'selectedFeatures' => ['tags'],
            'featureList' => ['tags' => 'Tags'],
            'targetProjectIds' => [2],
            'previewRows' => [],
        ];
        foreach (['replace' => 1, 'add_missing' => 0] as $mode => $count) {
            $xpath = $this->render('preview', $values + ['syncMode' => $mode]);
            $form = '//form[@id="fs-apply-form" and @method="post"]';
            $phrase = $form.'//*[@data-slot="typed-confirm"]';
            $this->assertSame(1, $xpath->query($form.'/input[@name="csrf_token"]')->length);
            $this->assertSame($count, $xpath->query($phrase.'//input[@name="confirmation" and @required]')->length);
            $this->assertSame($count, $xpath->query($form.'/input[@type="hidden" and @name="confirmed" and @value="1"]')->length);
            if ($count === 1) {
                $this->assertStringContainsString('replace', $xpath->evaluate('string('.$phrase.')'));
            }
        }
    }

    /** Catches the old text, which said kept columns would be removed and only open tasks counted. */
    public function testPreviewSaysWhichColumnsAreKept(): void
    {
        $xpath = $this->render('preview', [
            'sourceProjectName' => 'Source',
            'sourceProjectId' => 1,
            'selectedFeatures' => ['columns'],
            'featureList' => ['columns' => 'Columns'],
            'targetProjectIds' => [2],
            'syncMode' => 'replace',
            'previewRows' => [2 => [
                'project_id' => 2,
                'project_name' => 'Target',
                'features' => ['columns' => ['count_add' => 1, 'count_skip' => 0, 'count_replace' => 1]],
                'column_risks' => [9 => ['column' => ['title' => 'Shipped'], 'task_count' => 3]],
            ]],
        ]);
        $alert = preg_replace('/\s+/', ' ', $xpath->evaluate('string(//*[contains(@class, "fs-risk-alert")])'));
        $this->assertStringContainsString('will be kept', $alert);
        $this->assertStringContainsString('Shipped', $alert);
        $this->assertStringContainsString('3 task(s), open and closed', $alert);
        $this->assertStringNotContainsString('lose their column', $alert);
    }

    private function render(string $template, array $values): DOMXPath
    {
        $this->container['request'] = new Request($this->container, ['REQUEST_URI' => '/index.php']);
        $html = $this->container['template']->render('FeatureSync:sync/'.$template, $values);
        $document = new DOMDocument();
        $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);

        return new DOMXPath($document);
    }
}
