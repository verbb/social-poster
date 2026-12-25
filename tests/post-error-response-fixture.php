<?php
namespace verbb\auth {
    class Auth
    {
        public static function getInstance(): object
        {
            // The fixture token isn't stored, so reloading it finds nothing.
            return new class() {
                public function getTokens(): object
                {
                    return new class() {
                        public function getTokenById(int $id): mixed
                        {
                            return null;
                        }
                    };
                }
            };
        }

        public static function error(string $message, array $params = []): void
        {
        }
    }
}

namespace {
    $vendor = getenv('VERBB_SOCIAL_POSTER_TEST_VENDOR') ?: dirname(__DIR__) . '/vendor';
    require $vendor . '/autoload.php';
    require_once $vendor . '/yiisoft/yii2/Yii.php';
    require_once $vendor . '/craftcms/cms/src/Craft.php';

    spl_autoload_register(static function(string $class): void {
        $roots = [
            'verbb\\socialposter\\' => dirname(__DIR__) . '/src/',
            'verbb\\auth\\' => (getenv('VERBB_AUTH_TEST_SOURCE') ?: dirname(__DIR__) . '/vendor/verbb/auth') . '/src/',
        ];

        foreach ($roots as $prefix => $root) {
            if (str_starts_with($class, $prefix)) {
                $path = $root . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';

                if (is_file($path)) {
                    require $path;
                }
            }
        }
    }, true, true);

    use craft\elements\Entry;
    use GuzzleHttp\Client;
    use GuzzleHttp\Handler\MockHandler;
    use GuzzleHttp\HandlerStack;
    use GuzzleHttp\Psr7\Response;
    use verbb\auth\models\Token;
    use verbb\auth\providers\Twitter as TwitterProvider;
    use verbb\socialposter\accounts\Twitter;
    use verbb\socialposter\models\Payload;

    function check(string $label, bool $condition): void
    {
        if (!$condition) {
            throw new RuntimeException("Failed: {$label}");
        }

        echo "{$label}: PASS\n";
    }

    class FixtureProvider extends TwitterProvider
    {
        public function refreshToken(Token $token, bool $force = false): ?Token
        {
            return $token;
        }
    }

    class FixtureAccount extends Twitter
    {
        public Token $fixtureToken;
        public Client $fixtureClient;

        public function getToken(): ?Token
        {
            return $this->fixtureToken;
        }

        public function getClient(): Client
        {
            return $this->fixtureClient;
        }

        public function setFixtureProvider(FixtureProvider $provider): void
        {
            $this->_oauthProvider = $provider;
        }
    }

    class FixtureEntry extends Entry
    {
        public function init(): void
        {
        }
    }

    Craft::$app = new class() {
        public function getConfig(): object
        {
            return new class() {
                public function getGeneral(): object
                {
                    return (object)['pathParam' => 'p'];
                }
            };
        }
    };

    // Each case is the provider's response, then the data the failed post should keep.
    $cases = [
        'JSON error' => [new Response(403, ['Content-Type' => 'application/json'], '{"title":"Forbidden"}'), 'Forbidden', ['title' => 'Forbidden']],
        'HTML error page' => [new Response(502, ['Content-Type' => 'text/html'], '<html><body>Bad Gateway</body></html>'), 'Bad Gateway', []],
        'plain text error' => [new Response(503, ['Content-Type' => 'text/plain'], 'Service unavailable'), 'Service Unavailable', []],
        'JSON string error' => [new Response(500, ['Content-Type' => 'application/json'], '"Something went wrong"'), 'Internal Server Error', []],
        'empty error' => [new Response(500), 'Internal Server Error', []],
    ];

    foreach ($cases as $label => [$response, $reasonPhrase, $data]) {
        $account = new FixtureAccount(['name' => 'Twitter']);
        $account->fixtureToken = new Token(['tokenType' => Token::TOKEN_TYPE_OAUTH2, 'accessToken' => 'fixture-token']);
        $account->fixtureClient = new Client(['handler' => HandlerStack::create(new MockHandler([$response]))]);
        $account->setFixtureProvider(new FixtureProvider());

        $result = $account->sendPost(new Payload(['element' => new FixtureEntry(), 'message' => 'Message']));

        check("{$label}: post is recorded as failed", $result->success === false);
        check("{$label}: status is kept", $result->response === ['statusCode' => $response->getStatusCode(), 'reasonPhrase' => $reasonPhrase]);
        check("{$label}: data", $result->data === $data);
    }
}
