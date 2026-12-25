<?php

use Elcreator\aDataForSeo\Api\Transport;
use Elcreator\aDataForSeo\Gateway\Client as Gateway;
use Elcreator\aDataForSeo\Http\Controllers\GatewayController;
use Elcreator\aDataForSeo\Http\Controllers\SettingsController;
use Elcreator\aDataForSeo\Models\Key;
use Elcreator\aDataForSeo\Support\Keys;
use Elcreator\aDataForSeo\Support\Principal;
use Illuminate\Http\Request;

/**
 * The end of an ai.artur.work key: deleted or rotated there, or removed here.
 */

beforeEach(function () {
    adfsReset();
    adfsGatewayProject();
    AdfsTestCore::$loginUserId = 7;
});

/** Every request is answered with this status and body; `$during` runs before the answer. */
function adfsGatewaySays(int $status, array $body, ?Closure $during = null): void
{
    Gateway::useTransport(new class($status, $body, $during) implements Transport {
        public function __construct(private int $status, private array $body, private ?Closure $during)
        {
        }

        public function send(string $method, string $url, ?string $body, array $headers, int $timeout, int $connectTimeout): array
        {
            $this->during?->__invoke();

            return [$this->status, json_encode($this->body)];
        }
    });
}

function adfsKeyState(): array
{
    return json_decode((string) (new GatewayController())->state()->getContent(), true);
}

it('reports a key deleted at the gateway, and keeps it until it is replaced', function () {
    adfsGatewaySays(401, ['type' => 'error', 'error' => ['type' => 'authentication_error', 'message' => 'Invalid API key']]);

    $state = adfsKeyState();

    expect($state['ok'])->toBeTrue()->and($state['rejected'])->toBeTrue()->and($state['key']['scope'])->toBe('site')
        ->and(json_encode($state))->not->toContain('gw-live-key-0123456789')
        ->and(Key::query()->count())->toBe(1);
});

it('does not call a key rejected when the gateway is down or there is none', function () {
    adfsGatewaySays(503, []);
    expect(adfsKeyState()['rejected'])->toBeNull()->and(Keys::gatewayAccepted(Principal::forUser(7)))->toBeNull();

    Key::query()->delete();
    adfsGatewaySays(401, []);
    expect(adfsKeyState()['rejected'])->toBeNull();
});

it('does not blame a key saved while the gateway was refusing the old one', function (Closure $save) {
    adfsGatewaySays(401, [], $save);

    expect(adfsKeyState()['rejected'])->toBeNull();
})->with([
    'the site key replaced' => [fn () => Keys::saveGateway('site', null, 'gw-new-key-000000002')],
    'an own key added' => [fn () => Keys::saveGateway('user', 7, 'gw-own-key-000000001')],
]);

it('refreshes the balance of an accepted key', function () {
    adfsGatewaySays(200, ['balanceEur' => 3.25]);

    $state = adfsKeyState();

    expect($state['rejected'])->toBeFalse()->and((float) $state['key']['balance'])->toBe(3.25);
});

it('does not write the old key’s balance onto one saved meanwhile', function () {
    adfsGatewaySays(200, ['balanceEur' => 3.25], fn () => Keys::saveGateway('site', null, 'gw-new-key-000000002'));

    Keys::gatewayAccepted(Principal::forUser(7));

    expect(Key::query()->first()->balance)->toBeNull();
});

it('does not undo a charge booked while the gateway was answering', function () {
    Key::query()->update(['balance' => 10]);
    adfsGatewaySays(200, ['balanceEur' => 10], fn () => Key::query()->update(['balance' => 4]));

    Keys::gatewayAccepted(Principal::forUser(7));

    expect(Key::query()->first()->balance)->toBe(4.0);
});

it('lets a manager who may only spend remove their own key, not the site’s', function () {
    adfsUser(8, ['adataforseo', 'adataforseo_spend']);
    AdfsTestCore::$loginUserId = 8;
    Keys::saveGateway('user', 8, 'gw-own-key-000000001');
    $delete = fn (string $scope) => (new SettingsController())->deleteKey(Request::create('/key/delete', 'POST', ['scope' => $scope, 'provider' => 'gateway']))->getStatusCode();

    expect($delete('site'))->toBe(403)->and($delete('user'))->toBe(200)
        ->and(Keys::gatewayFor(Principal::forUser(8))->apiKey())->toBe('gw-live-key-0123456789');
});

it('has the texts the page shows for it', function () {
    $english = require dirname(__DIR__, 2) . '/lang/en/global.php';

    foreach (['remove_own', 'remove_site', 'remove_note', 'rejected_badge', 'rejected_own', 'rejected_site', 'rejected_ask', 'reconnect', 'one_per_site'] as $key) {
        expect($english)->toHaveKey('ui_gateway_' . $key);
    }
});
