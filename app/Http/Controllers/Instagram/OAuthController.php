<?php

namespace App\Http\Controllers\Instagram;

use App\Actions\Instagram\ConnectInstagramAccount;
use App\Clients\InstagramClient;
use App\Exceptions\BitrixApiException;
use App\Exceptions\InstagramAccountChoiceException;
use App\Exceptions\InstagramApiException;
use App\Http\Controllers\Controller;
use App\Models\Portal;
use App\Support\SignedState;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/**
 * Meta login of the Instagram API with Unified login (Facebook Login for Business),
 * opened in a separate window from the settings page.
 *
 * The encrypted settings token travels through Meta as `state`, so the callback
 * knows which portal and open line the account is being connected to and cannot be
 * called for somebody else's portal.
 */
class OAuthController extends Controller
{
    public function start(Request $request, InstagramClient $instagram): RedirectResponse
    {
        $state = SignedState::read($request->query('state'));

        abort_if($state === null || ! is_numeric($state['line'] ?? null), 403, 'Ссылка устарела. Откройте настройки коннектора заново.');

        return redirect()->away($instagram->loginUrl((string) $request->query('state')));
    }

    public function callback(Request $request, ConnectInstagramAccount $connect): Response
    {
        $state = SignedState::read($request->query('state'));
        $portal = $state === null ? null : Portal::query()->where('is_active', true)->find($state['portal'] ?? null);

        if ($state === null || $portal === null || ! is_numeric($state['line'] ?? null)) {
            return $this->result(false, 'Ссылка устарела. Откройте настройки коннектора в Битрикс24 и подключите аккаунт заново.', 403);
        }

        if ($request->filled('error') || ! $request->filled('code')) {
            return $this->result(false, 'Meta не выдала доступ: вход отменён или в доступе отказано.', 400);
        }

        try {
            $account = $connect->handle(
                $portal,
                (int) $state['line'],
                is_numeric($state['user'] ?? null) && (int) $state['user'] > 0 ? (int) $state['user'] : null,
                (string) $request->query('code'),
            );
        } catch (InstagramAccountChoiceException $exception) {
            return $this->result(false, $exception->getMessage(), 422);
        } catch (InstagramApiException|BitrixApiException|ConnectionException $exception) {
            Log::warning('Instagram account was not connected.', [
                'portal' => $portal->id,
                'error' => $exception->getMessage(),
            ]);

            return $this->result(false, 'Не удалось подключить аккаунт: '.$exception->getMessage(), 502);
        }

        return $this->result(
            true,
            'Аккаунт @'.($account->username ?? $account->ig_user_id).' подключён к открытой линии.',
            messagingDisabled: $account->messaging_disabled_at !== null,
        );
    }

    private function result(bool $success, string $message, int $status = 200, bool $messagingDisabled = false): Response
    {
        return response()->view('instagram.oauth-result', [
            'success' => $success,
            'message' => $message,
            'messagingDisabled' => $messagingDisabled,
        ], $status);
    }
}
