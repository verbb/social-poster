<?php
namespace verbb\socialposter\controllers;

use verbb\socialposter\SocialPoster;

use Craft;
use craft\elements\User;
use craft\web\Controller;

use yii\web\Response;

use verbb\auth\Auth;
use verbb\auth\helpers\Session;

use Throwable;

class AuthController extends Controller
{
    // Properties
    // =========================================================================

    protected array|int|bool $allowAnonymous = ['callback'];


    // Public Methods
    // =========================================================================

    public function beforeAction($action): bool
    {
        // Don't require CSRF validation for callback requests
        if ($action->id === 'callback') {
            $this->enableCsrfValidation = false;
        }

        return parent::beforeAction($action);
    }

    public function actionConnect(): ?Response
    {
        $this->requirePermission('socialPoster-accounts');
        $this->requirePostRequest();

        $accountHandle = $this->request->getRequiredParam('account');

        try {
            if (!($account = SocialPoster::$plugin->getAccounts()->getAccountByHandle($accountHandle))) {
                return $this->asFailure(Craft::t('social-poster', 'Unable to find account “{account}”.', ['account' => $accountHandle]));
            }

            // Keep track of which account instance is for, so we can fetch it in the callback
            Session::set('accountHandle', $accountHandle);

            // Keep track of who started the connection, so the callback only saves a token they're allowed to
            Session::set('socialPosterUserId', Craft::$app->getUser()->getId());

            return Auth::$plugin->getOAuth()->connect('social-poster', $account);
        } catch (Throwable $e) {
            SocialPoster::error('Unable to authorize connect “{account}”: “{message}” {file}:{line}', [
                'account' => $accountHandle,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return $this->asFailure(Craft::t('social-poster', 'Unable to authorize connect “{account}”.', ['account' => $accountHandle]));
        }
    }

    public function actionCallback(): ?Response
    {
        // Restore the session data that we saved before authorization redirection from the cache back to session
        Session::restoreSession($this->request->getParam('state'));

        // Get both the origin (failure) and redirect (success) URLs
        $origin = Session::get('origin');
        $redirect = Session::get('redirect');

        if (!$this->_canConnect(Session::get('socialPosterUserId'))) {
            Session::setError('social-poster', Craft::t('social-poster', 'You don’t have permission to connect this account.'), true);

            return $this->redirect($origin);
        }

        // Get the account we're current authorizing
        if (!($accountHandle = Session::get('accountHandle'))) {
            Session::setError('social-poster', Craft::t('social-poster', 'Unable to find account.'), true);

            return $this->redirect($origin);
        }

        if (!($account = SocialPoster::$plugin->getAccounts()->getAccountByHandle($accountHandle))) {
            Session::setError('social-poster', Craft::t('social-poster', 'Unable to find account “{account}”.', ['account' => $accountHandle]), true);

            return $this->redirect($origin);
        }

        try {
            // Fetch the access token from the account and create a Token for us to use
            $token = Auth::$plugin->getOAuth()->callback('social-poster', $account);

            if (!$token) {
                Session::setError('social-poster', Craft::t('social-poster', 'Unable to fetch token.'), true);

                return $this->redirect($origin);
            }

            // Save the token to the Auth plugin, with a reference to this account
            $token->reference = $account->id;
            Auth::$plugin->getTokens()->upsertToken($token);
        } catch (Throwable $e) {
            $error = Craft::t('social-poster', 'Unable to process callback for “{account}”: “{message}” {file}:{line}', [
                'account' => $accountHandle,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            SocialPoster::error($error);

            // Show the error detail in the CP
            Craft::$app->getSession()->setFlash('social-poster:callback-error', $error);

            return $this->redirect($origin);
        }

        Session::setNotice('social-poster', Craft::t('social-poster', '{provider} connected.', ['provider' => $account->providerName]), true);

        return $this->redirect($redirect);
    }

    public function actionDisconnect(): ?Response
    {
        $this->requirePermission('socialPoster-accounts');
        $this->requirePostRequest();

        $accountHandle = $this->request->getRequiredParam('account');

        if (!($account = SocialPoster::$plugin->getAccounts()->getAccountByHandle($accountHandle))) {
            return $this->asFailure(Craft::t('social-poster', 'Unable to find account “{account}”.', ['account' => $accountHandle]));
        }

        // Delete all tokens for this account
        Auth::$plugin->getTokens()->deleteTokenByOwnerReference('social-poster', $account->id);

        return $this->asModelSuccess($account, Craft::t('social-poster', '{provider} disconnected.', ['provider' => $account->providerName]), 'account');
    }


    // Private Methods
    // =========================================================================

    private function _canConnect(mixed $userId): bool
    {
        if (!is_int($userId) && !(is_string($userId) && ctype_digit($userId))) {
            return false;
        }

        $user = Craft::$app->getUsers()->getUserById((int)$userId);

        return $user
            && $user->getStatus() === User::STATUS_ACTIVE
            && !$user->locked
            && !$user->passwordResetRequired
            && $user->can('socialPoster-accounts');
    }
}
