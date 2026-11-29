<?php
namespace verbb\socialposter\controllers;

use verbb\socialposter\SocialPoster;
use verbb\socialposter\base\AccountInterface;
use verbb\socialposter\records\Account as AccountRecord;

use Craft;
use craft\helpers\App;
use craft\helpers\ArrayHelper;
use craft\helpers\Json;
use craft\web\Controller;

use yii\web\BadRequestHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

class AccountsController extends Controller
{
    // Public Methods
    // =========================================================================

    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }

        $this->requireCpRequest();
        $this->requirePermission('socialPoster-accounts');

        return true;
    }

    public function actionIndex(): Response
    {
        $accounts = SocialPoster::$plugin->getAccounts()->getAllAccounts();

        return $this->renderTemplate('social-poster/accounts', [
            'accounts' => $accounts,
        ]);
    }

    public function actionEdit(?string $handle = null, AccountInterface $account = null): Response
    {
        $accountsService = SocialPoster::$plugin->getAccounts();

        if ($account === null) {
            if ($handle !== null) {
                $account = $accountsService->getAccountByHandle($handle);

                if ($account === null) {
                    throw new NotFoundHttpException('Account not found');
                }
            }
        }

        $allAccountTypes = $accountsService->getAllAccountTypes();

        $accountInstances = [];
        $accountOptions = [];

        foreach ($allAccountTypes as $accountType) {
            /** @var AccountInterface $accountInstance */
            $accountInstance = Craft::createObject($accountType);

            if ($account === null) {
                $account = $accountInstance;
            }

            $accountInstances[$accountType] = $accountInstance;

            $accountOptions[] = [
                'value' => $accountType,
                'label' => $accountInstance::displayName(),
            ];
        }

        // Sort them by name
        ArrayHelper::multisort($accountOptions, 'label');

        if ($handle && $accountsService->getAccountByHandle($handle)) {
            $title = trim($account->name) ?: Craft::t('social-poster', 'Edit Account');
        } else {
            $title = Craft::t('social-poster', 'Create a new account');
        }

        return $this->renderTemplate('social-poster/accounts/_edit', [
            'title' => $title,
            'account' => $account,
            'accountOptions' => $accountOptions,
            'accountInstances' => $accountInstances,
            'accountTypes' => $allAccountTypes,
        ]);
    }

    public function actionSave(): ?Response
    {
        $this->requirePostRequest();

        $accountsService = SocialPoster::$plugin->getAccounts();
        $accountId = $this->request->getParam('accountId') ?: null;
        $type = $this->request->getParam('type');

        if ($accountId) {
            $oldAccount = $accountsService->getAccountById($accountId);

            if (!$oldAccount) {
                throw new BadRequestHttpException("Invalid account ID: $accountId");
            }
        }

        $handle = $this->request->getParam('handle');
        $settings = $this->request->getParam("types.$type");

        $account = $accountsService->createAccount([
            'id' => $accountId,
            'type' => $type,
            'name' => $this->request->getParam('name'),
            'handle' => $handle,
            'enabled' => (bool)$this->request->getParam('enabled'),
            'autoPost' => (bool)$this->request->getParam('autoPost'),
            'settings' => $settings,
        ]);

        if ($error = $this->_environmentSettingsError($account, $handle, $settings)) {
            [$attribute, $message] = $error;

            $account->addError($attribute, $message);

            return $this->asModelFailure($account, Craft::t('social-poster', 'Couldn’t save account.'), 'account');
        }

        if (!$accountsService->saveAccount($account)) {
            return $this->asModelFailure($account, Craft::t('social-poster', 'Couldn’t save account.'), 'account');
        }

        return $this->asModelSuccess($account, Craft::t('social-poster', 'Account saved.'), 'account');
    }

    public function actionReorder(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        $accountIds = Json::decode($this->request->getRequiredBodyParam('ids'));
        SocialPoster::$plugin->getAccounts()->reorderAccounts($accountIds);

        return $this->asSuccess();
    }

    public function actionDelete(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        $accountId = $this->request->getRequiredBodyParam('id');

        SocialPoster::$plugin->getAccounts()->deleteAccountById($accountId);

        return $this->asSuccess();
    }

    public function actionRefreshSettings(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        $accountsService = SocialPoster::$plugin->getAccounts();

        $accountHandle = $this->request->getRequiredBodyParam('account');
        $setting = $this->request->getRequiredBodyParam('setting');

        $account = $accountsService->getAccountByHandle($accountHandle);

        if (!$account) {
            throw new BadRequestHttpException("Invalid account: $accountHandle");
        }

        return $this->asJson($account->getAccountSettings($setting, false));
    }


    // Private Methods
    // =========================================================================

    private function _environmentSettingsError(AccountInterface $account, mixed $handle, mixed $settings): ?array
    {
        // Settings are resolved with `App::parseEnv()`, so only admins can point them at a server environment variable.
        if (Craft::$app->getRequest()->getIsConsoleRequest() || Craft::$app->getUser()->getIsAdmin()) {
            return null;
        }

        // Read the settings the way `createAccount()` merges them into the account.
        if (is_string($settings)) {
            $settings = Json::decodeIfJson($settings);
        }

        $posted = is_array($settings) ? $settings : [];

        // Config file settings replace posted values in `createAccount()`, so the user can't change them here.
        $overrides = is_string($handle) && $handle !== '' ? SocialPoster::$plugin->getAccounts()->getAccountOverrides($handle) : [];
        $posted = array_diff_key($posted, $overrides);
        $credentials = array_values(array_diff(['clientId', 'clientSecret'], array_keys($overrides)));

        // Compare against what's saved in the database, as loaded accounts already include config file settings.
        $record = $account->id ? AccountRecord::findOne(['id' => $account->id]) : null;
        $stored = $record ? Json::decodeIfJson($record->settings ?? '') : [];
        $stored = is_array($stored) ? $stored : [];

        // A reference an admin already saved can stay, but a new or changed one can't.
        foreach ($this->_environmentReferences($posted) as [$path, $value]) {
            if ($this->_valueAt($stored, $path) !== $value) {
                return [$path[0], Craft::t('social-poster', 'Only admins can use environment variables here.')];
            }
        }

        // Provider hosts are fixed, so only a change of provider can send saved credentials somewhere new.
        if (!$record || $record->type === get_class($account)) {
            return null;
        }

        foreach ($credentials as $attribute) {
            $saved = $stored[$attribute] ?? null;

            if ($saved === null || $saved === '' || $saved === []) {
                continue;
            }

            $carried = !array_key_exists($attribute, $posted) || $posted[$attribute] === $saved;

            if ($carried && $this->_containsEnvironmentReference($saved)) {
                return [$attribute, Craft::t('social-poster', 'Enter the credentials again after changing where this connects.')];
            }
        }

        return null;
    }

    private function _environmentReferences(array $settings, array $path = []): array
    {
        $references = [];

        foreach ($settings as $key => $value) {
            if (is_array($value)) {
                array_push($references, ...$this->_environmentReferences($value, [...$path, $key]));
            } elseif ($this->_containsEnvironmentReference($value)) {
                $references[] = [[...$path, $key], $value];
            }
        }

        return $references;
    }

    private function _valueAt(array $settings, array $path): mixed
    {
        foreach ($path as $key) {
            if (!is_array($settings) || !array_key_exists($key, $settings)) {
                return null;
            }

            $settings = $settings[$key];
        }

        return $settings;
    }

    private function _containsEnvironmentReference(mixed $value): bool
    {
        if (is_array($value)) {
            foreach ($value as $item) {
                if ($this->_containsEnvironmentReference($item)) {
                    return true;
                }
            }

            return false;
        }

        if (!is_string($value) || !str_contains($value, '$')) {
            return false;
        }

        // The `${VAR}`, `$VAR` and `/$VAR/` forms that `App::parseEnv()` resolves. Some Craft 4 releases resolve a few
        // more shapes, so a value the installed version would change counts as well.
        return preg_match('/\$\{\w+}/', $value) === 1
            || preg_match('/(?<=^|\/)\$\w+(?=$|\/)/', $value) === 1
            || (preg_match('/\$\w/', $value) === 1 && App::parseEnv($value) !== $value);
    }
}
