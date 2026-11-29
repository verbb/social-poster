<?php
namespace verbb\socialposter\controllers;

use verbb\socialposter\SocialPoster;

use Craft;
use craft\web\Controller;

class PluginController extends Controller
{
    // Public Methods
    // =========================================================================

    public function beforeAction($action)
    {
        if (!parent::beforeAction($action)) {
            return false;
        }

        $this->requirePermission('social-poster:settings');

        return true;
    }

    public function actionSettings()
    {
        $settings = SocialPoster::$plugin->getSettings();

        return $this->renderTemplate('social-poster/settings', [
            'settings' => $settings,
        ]);
    }

}
