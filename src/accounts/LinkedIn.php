<?php
namespace verbb\socialposter\accounts;

use verbb\socialposter\base\OAuthAccount;
use verbb\socialposter\models\Payload;
use verbb\socialposter\models\PostResponse;

use Craft;

use Throwable;

use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use verbb\auth\providers\LinkedIn as LinkedInProvider;

class LinkedIn extends OAuthAccount
{
    // Static Methods
    // =========================================================================

    public static function getOAuthProviderClass(): string
    {
        return LinkedInProvider::class;
    }


    // Properties
    // =========================================================================

    public static string $providerHandle = 'linkedIn';

    public ?string $endpoint = 'person';
    public ?string $organizationId = null;


    // Public Methods
    // =========================================================================

    public function getOAuthProviderConfig(): array
    {
        $config = parent::getOAuthProviderConfig();

        // Use the "Posts API"
        // https://learn.microsoft.com/en-us/linkedin/marketing/integrations/community-management/shares/posts-api
        $config['restProtocolVersion'] = '2.0.0';
        // LinkedIn retires each API version about a year after its release. Use the version this plugin was
        // tested against, but let a `config.restVersion` override move a site to a newer version between releases.
        $config['restVersion'] = $this->config['restVersion'] ?? '202609';

        // We need to reset the default scopes, because different ones are required depending on whether
        // posting to a personal page, or an organization. This is because the "Community Management API"
        // which is needed to post to an organisation can be the only product for a LinkedIn app.
        $config['defaultScopes'] = [];

        return $config;
    }

    public function getDefaultScopes(): array
    {
        // Posting to a personal page can be done with the "Share on LinkedIn" which doesn't require application.
        if ($this->endpoint === 'person') {
            return [
                'openid',
                'email',
                'profile',
                'w_member_social',
            ];
        }

        // Posting to a company page requires the "Community Management API" permission.
        if ($this->endpoint === 'organization') {
            return [
                'w_organization_social',
                'r_organization_social',
            ];
        }

        return [];
    }

    public function getResponseUrl($data): ?string
    {
        return $data['updateUrl'] ?? null;
    }

    public function sendPost(Payload $payload): PostResponse
    {
        try {
            $ownerUrn = '';
            $endpoint = $this->endpoint;

            if ($endpoint === 'person') {
                $response = $this->request('GET', 'userinfo');
                $profileId = $response['sub'] ?? null;

                $ownerUrn = 'urn:li:person:' . $profileId;
            } elseif ($endpoint === 'organization') {
                $ownerUrn = 'urn:li:organization:' . $this->organizationId;
            }

            $content = [
                'author' => $ownerUrn,
                'commentary' => $payload->message,
                'visibility' => 'PUBLIC',
                'lifecycleState' => 'PUBLISHED',
                'isReshareDisabledByAuthor' => false,
                'distribution' => [
                    'feedDistribution' => 'MAIN_FEED',
                    'targetEntities' => [],
                    'thirdPartyDistributionChannels' => [],
                ],
            ];

            if ($payload->picture) {
                // Images are required to be uploaded first via 2 separate API calls.
                // Generate an asset request first, which will tell us where to upload and the Asset URN.
                $response = $this->request('POST', 'https://api.linkedin.com/rest/images', [
                    'query' => [
                        'action' => 'initializeUpload',
                    ],
                    'json' => [
                        'initializeUploadRequest' => [
                            'owner' => $ownerUrn,
                        ],
                    ],
                ]);

                $uploadUrl = $response['value']['uploadUrl'] ?? null;
                $imageUrn = $response['value']['image'] ?? null;

                if ($uploadUrl && $imageUrn) {
                    // Resolve asset URLs against the entry's site and download without LinkedIn credentials.
                    $imageUrl = UriResolver::resolve(new Uri($payload->element->getSite()->getBaseUrl()), new Uri($payload->picture));
                    $imageBody = Craft::createGuzzleClient()->request('GET', (string)$imageUrl)->getBody();

                    // Upload the image itself
                    $response = $this->request('PUT', $uploadUrl, [
                        'body' => $imageBody,
                    ]);

                    $content['content']['media']['id'] = $imageUrn;
                }
            }

            // If we're sharing a URL, make it an article.
            // https://learn.microsoft.com/en-us/linkedin/marketing/integrations/ads/advertising-targeting/version/article-ads-integrations?view=li-lms-2023-11&tabs=http#create-article-content
            if ($payload->url) {
                $content['content']['article'] = [
                    'source' => $payload->url,
                    'title' => $payload->title,
                    'description' => $payload->message,
                ];

                // LinkedIn doesn't support scraping, so if there's an image, it's been uploaded and set elsewhere
                // in the payload, so we need to move it.
                $imageId = $content['content']['media']['id'] ?? null;

                if ($imageId) {
                    $content['content']['article']['thumbnail'] = $imageId;

                    // Remove the image content, LinkedIn can only be one type of post
                    unset($content['content']['media']);
                }
            }

            // We have to use the full URL here, the client will assume `api.linkedin.com/v2`.
            $response = $this->sendRequest($payload->element, 'https://api.linkedin.com/rest/posts', $content);

            return $this->getPostResponse($response);
        } catch (Throwable $e) {
            return $this->getPostExceptionResponse($e);
        }
    }


    // Protected Methods
    // =========================================================================

    protected function defineRules(): array
    {
        $rules = parent::defineRules();

        $rules[] = [
            ['organizationId'], 'required', 'when' => function($model) {
                return $model->enabled && $model->endpoint === 'organization';
            },
        ];

        return $rules;
    }

}
