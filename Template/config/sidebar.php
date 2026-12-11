<li <?= $this->app->checkMenuSelection('FeatureSyncController', '', 'FeatureSync') ?>>
    <?= $this->url->link(t('Feature Sync'), 'FeatureSyncController', 'index', ['plugin' => 'FeatureSync']) ?>
</li>
