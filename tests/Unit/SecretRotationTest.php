<?php

use Elcreator\aDataForSeo\Api\Client;
use Elcreator\aDataForSeo\Gateway\Client as Gateway;
use Elcreator\aDataForSeo\Http\Controllers\BootstrapController;
use Elcreator\aDataForSeo\Http\Controllers\GatewayController;
use Elcreator\aDataForSeo\Http\Controllers\SettingsController;
use Elcreator\aDataForSeo\Models\Key;
use Elcreator\aDataForSeo\Services\Actor;
use Elcreator\aDataForSeo\Services\Jobs;
use Elcreator\aDataForSeo\Services\WorkbenchException;
use Elcreator\aDataForSeo\Support\Crypt;
use Elcreator\aDataForSeo\Support\Keys;
use Elcreator\aDataForSeo\Support\Principal;
use Illuminate\Http\Request;

/**
 * The encryption secret is generated for the person, who never sees it: it can be moved,
 * rotated and even lost without anyone knowing what it was. The same as in aIMage, and only
 * for the ai.artur.work key: the DataForSEO login keeps its own rules.
 */

function adfsSecretFile(): string
{
    return rtrim(EVO_CORE_PATH, '/\\') . '/custom/adataforseo.secret';
}

function adfsUseSecret(?string $secret, ?string $previous = null): void
{
    $secret === null ? putenv('ADATAFORSEO_SECRET') : putenv('ADATAFORSEO_SECRET=' . $secret);
    $previous === null ? putenv('ADATAFORSEO_SECRET_PREVIOUS') : putenv('ADATAFORSEO_SECRET_PREVIOUS=' . $previous);
    Crypt::flush();
}

function adfsDropSecretFile(): void
{
    if (is_file(adfsSecretFile())) {
        unlink(adfsSecretFile());
    }
}

/** @return array{0: int, 1: array} */
function adfsAnswer($response): array
{
    return [$response->getStatusCode(), json_decode((string) $response->getContent(), true)];
}

beforeEach(function () {
    adfsReset();
    adfsDropSecretFile();
    adfsUser(7, ['adataforseo', 'adataforseo_spend', 'adataforseo_manage']);
    AdfsTestCore::$loginUserId = 7;
});

afterEach(function () {
    adfsUseSecret('adfs-test-secret');       // what tests/bootstrap.php sets for the other files
    adfsDropSecretFile();
});

it('rewrites a saved gateway key after a rotation, so the old secret can go', function () {
    adfsUseSecret('first-secret');
    Keys::saveGateway('site', null, 'gw-site-key-00000001');
    Keys::saveGateway('user', 7, 'gw-own-key-000000001');
    $before = Key::query()->pluck('password_enc', 'id')->all();

    adfsUseSecret('second-secret', 'first-secret');

    expect(Keys::gatewayFor(Principal::forUser(7))->apiKey())->toBe('gw-own-key-000000001')
        ->and(Keys::gatewayFor(Principal::forUser(8))->apiKey())->toBe('gw-site-key-00000001');

    $after = Key::query()->pluck('password_enc', 'id')->all();
    expect(array_intersect_assoc($before, $after))->toBe([])->and(array_filter($after, Crypt::needsRotation(...)))->toBe([]);

    adfsUseSecret('second-secret');
    expect(Keys::gatewayFor(Principal::forUser(7))->apiKey())->toBe('gw-own-key-000000001')
        ->and(Keys::gatewayFor(Principal::forUser(8))->apiKey())->toBe('gw-site-key-00000001')
        // Read again under the same secret: nothing is rewritten.
        ->and(Key::query()->pluck('password_enc', 'id')->all())->toBe($after);
});

it('moves from the generated file to ADATAFORSEO_SECRET without a manual step', function () {
    adfsUseSecret(null);
    Keys::saveGateway('site', null, 'gw-site-key-00000001');
    expect(is_file(adfsSecretFile()))->toBeTrue();

    adfsUseSecret('chosen-later');
    expect(Keys::gatewayFor(Principal::forUser(7))->apiKey())->toBe('gw-site-key-00000001');

    adfsDropSecretFile();
    Crypt::flush();
    expect(Keys::gatewayFor(Principal::forUser(7))->apiKey())->toBe('gw-site-key-00000001');
});

it('does not put an old key back over one saved meanwhile', function () {
    adfsUseSecret('first-secret');
    $stale = Keys::saveGateway('site', null, 'gw-old-key-000000001');

    adfsUseSecret('second-secret', 'first-secret');
    Keys::saveGateway('site', null, 'gw-new-key-000000002');
    Keys::gatewayCredentialsOf($stale);

    expect(Keys::gatewayFor(Principal::forUser(7))->apiKey())->toBe('gw-new-key-000000002');
});

it('says that a saved key cannot be read instead of "no key", until it is replaced', function () {
    adfsUseSecret('gone-for-good');
    $project = adfsGatewayProject([], 8);  // saves the site's gateway key

    adfsUseSecret('a-different-one');

    [, $boot] = adfsAnswer((new BootstrapController())->show());
    expect($boot['key']['present'])->toBeFalse()
        ->and($boot['keys']['gateway']['unreadable'])->toBe(['own' => false, 'site' => true])
        ->and($boot['keys']['own'])->not->toHaveKey('unreadable');

    expect(adfsAnswer((new GatewayController())->verify())[1]['error'])->toBe('error_gateway_key_unreadable');

    try {
        (new Jobs())->start('audit', $project, [], Actor::for(7));
        $this->fail('a job started without a readable key');
    } catch (WorkbenchException $e) {
        expect($e->getMessage())->toBe(\Elcreator\aDataForSeo\Support\Lang::get('aDataForSeo::global.error_gateway_key_unreadable'));
    }

    Keys::saveGateway('site', null, 'gw-new-key-000000002');
    expect(Keys::gatewayUnreadable(7))->toBe(['own' => false, 'site' => false])
        ->and(Keys::gatewayFor(Principal::forUser(7))->apiKey())->toBe('gw-new-key-000000002');
});

it('describes the site key it falls back to when the manager’s own cannot be read', function () {
    adfsUseSecret('gone-for-good');
    Keys::saveGateway('user', 7, 'gw-own-key-000000001')->forceFill(['balance' => 1])->save();
    adfsUseSecret('a-different-one');
    Keys::saveGateway('site', null, 'gw-site-key-00000001')->forceFill(['balance' => 99])->save();

    $key = Keys::describeGateway(Principal::forUser(7));

    expect($key['present'])->toBeTrue()->and($key['scope'])->toBe('site')->and($key['balance'])->toBe(99.0)
        ->and($key['unreadable'])->toBe(['own' => true, 'site' => false]);
});

it('does not call a missing key unreadable', function () {
    expect(Keys::gatewayUnreadable(7))->toBe(['own' => false, 'site' => false]);
});

it('leaves a DataForSEO login as it is saved', function () {
    adfsUseSecret('first-secret');
    Keys::save('site', null, 'login@example.test', 'hunter2', 'prod');
    $before = Key::query()->value('password_enc');

    adfsUseSecret('second-secret', 'first-secret');

    expect(Keys::for(Principal::forUser(7)))->not->toBeNull()->and(Key::query()->value('password_enc'))->toBe($before);
});

it('puts the previous key back whole after a refused one', function () {
    adfsUseSecret('first-secret');
    $meta = ['top_up_url' => 'https://gateway.example.test/top-up', 'cap_eur' => 5];
    Keys::saveGateway('site', null, 'gw-good-key-00000001')->forceFill(['subscriptions' => $meta])->save();

    Gateway::useTransport(new class implements \Elcreator\aDataForSeo\Api\Transport {
        public function send(string $method, string $url, ?string $body, array $headers, int $timeout, int $connectTimeout): array
        {
            return [401, json_encode(['type' => 'error', 'error' => ['type' => 'authentication_error', 'message' => 'Bad key.']])];
        }
    });
    [$status] = adfsAnswer((new GatewayController())->key(Request::create('/gateway/key', 'POST', ['scope' => 'site', 'key' => 'gw-wrong-key-00000002'])));

    expect($status)->toBe(502)->and(Key::query()->first()->subscriptions)->toBe($meta)
        ->and(Keys::gatewayFor(Principal::forUser(7))->apiKey())->toBe('gw-good-key-00000001');
});

it('puts the previous DataForSEO login back whole after a wrong password', function () {
    $dates = ['backlinks' => '2099-01-01 00:00:00 +00:00', 'llm_mentions' => null];
    Keys::save('site', null, 'login@example.test', 'right-password', 'prod')->forceFill(['balance' => 12.5, 'subscriptions' => $dates])->save();

    Client::useTransport(new class implements \Elcreator\aDataForSeo\Api\Transport {
        public function send(string $method, string $url, ?string $body, array $headers, int $timeout, int $connectTimeout): array
        {
            return [401, json_encode(['status_code' => 40100, 'status_message' => 'You are not Authorized to Access this Resource.'])];
        }
    });
    [$status] = adfsAnswer((new SettingsController())->key(Request::create('/key', 'POST', ['scope' => 'site', 'env' => 'prod', 'login' => 'login@example.test', 'password' => 'wrong-password'])));

    $key = Keys::describe(Principal::forUser(7));
    expect($status)->toBeGreaterThanOrEqual(400)
        ->and(Key::query()->first()->subscriptions)->toBe($dates)
        ->and(Keys::for(Principal::forUser(7))->password())->toBe('right-password')
        ->and($key['balance'])->toBe(12.5)->and($key['subscriptions']['backlinks'])->toBeTrue();
});

it('still opens with a login whose subscriptions an earlier version encoded twice', function () {
    Keys::save('site', null, 'login@example.test', 'right-password', 'prod')->forceFill(['subscriptions' => json_encode(['backlinks' => '2099-01-01'])])->save();

    expect(Keys::describe(Principal::forUser(7))['subscriptions'])->toBe(['backlinks' => false, 'llm_mentions' => false]);
});
