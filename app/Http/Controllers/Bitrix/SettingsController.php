<?php

namespace App\Http\Controllers\Bitrix;

use App\Actions\Bitrix\AuthenticatePlacement;
use App\Actions\Instagram\DisconnectInstagramAccount;
use App\Actions\Instagram\VerifyMessagingAccess;
use App\Exceptions\InstagramApiException;
use App\Http\Controllers\Controller;
use App\Models\InstagramAccount;
use App\Models\Portal;
use App\Support\SignedState;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/**
 * Connector settings page that Bitrix24 opens in a slider from the open-line settings.
 *
 * The first request comes from Bitrix24 and is authenticated by the user's access token.
 * After that the page identifies itself with a short-lived encrypted token, because
 * cookies do not work reliably inside the Bitrix24 iframe.
 */
class SettingsController extends Controller
{
    public function __construct(private readonly AuthenticatePlacement $authenticatePlacement) {}

    public function show(Request $request, VerifyMessagingAccess $verifyMessagingAccess): Response
    {
        $context = $this->context($request);

        $this->recheckMessagingAccess($this->account($context), $verifyMessagingAccess);

        return $this->render($context);
    }

    /**
     * Choose the employee replies written in the Instagram app are shown as.
     */
    public function updateEchoUser(Request $request): Response|RedirectResponse
    {
        $context = $this->context($request);
        $account = $this->account($context);

        abort_if($account === null, 404);

        $echoUserId = filter_var($request->input('echo_user_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        if ($echoUserId === false) {
            return $this->render($context, 'Укажите ID сотрудника Битрикс24 — целое число больше нуля.', 422);
        }

        $account->update(['echo_user_id' => $echoUserId]);

        return $this->backToSettings($context);
    }

    public function disconnect(Request $request, DisconnectInstagramAccount $disconnect): RedirectResponse
    {
        $context = $this->context($request);
        $account = $this->account($context);

        if ($account !== null) {
            $disconnect->handle($account, unsubscribe: true, deactivateLine: true);
        }

        return $this->backToSettings($context);
    }

    /**
     * @return array{portal: Portal, line: int|null, user: int}
     */
    private function context(Request $request): array
    {
        $state = SignedState::read($request->input('token'));

        if ($state !== null) {
            $portal = Portal::query()->where('is_active', true)->find($state['portal'] ?? null);

            abort_if($portal === null, 403);

            return ['portal' => $portal, 'line' => $state['line'] ?? null, 'user' => (int) ($state['user'] ?? 0)];
        }

        $placement = $this->authenticatePlacement->handle(
            $request->input('member_id'),
            $request->input('AUTH_ID'),
        );

        abort_if($placement === null, 403, 'Откройте настройки коннектора из Битрикс24.');

        $options = json_decode((string) $request->input('PLACEMENT_OPTIONS'), true);
        $line = is_array($options) && is_numeric($options['LINE'] ?? null) ? (int) $options['LINE'] : null;

        return ['portal' => $placement['portal'], 'line' => $line, 'user' => $placement['user_id']];
    }

    /**
     * @param  array{portal: Portal, line: int|null, user: int}  $context
     */
    private function account(array $context): ?InstagramAccount
    {
        if ($context['line'] === null) {
            return null;
        }

        return $context['portal']->instagramAccounts()->active()->where('line_id', $context['line'])->first();
    }

    /**
     * The owner opens the messages in the Instagram app and comes back to this page, so an
     * account known to keep them closed is asked again every time the page is shown.
     * When the check cannot be repeated, the page keeps the warning it already has.
     */
    private function recheckMessagingAccess(?InstagramAccount $account, VerifyMessagingAccess $verifyMessagingAccess): void
    {
        if ($account === null || $account->messaging_disabled_at === null || $account->access_lost_at !== null) {
            return;
        }

        try {
            $verifyMessagingAccess->handle($account);
        } catch (InstagramApiException|ConnectionException $exception) {
            Log::info('Messaging access of an Instagram account was not checked again.', [
                'account' => $account->id,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * @param  array{portal: Portal, line: int|null, user: int}  $context
     */
    private function token(array $context): string
    {
        return SignedState::issue([
            'portal' => $context['portal']->id,
            'line' => $context['line'],
            'user' => $context['user'],
        ]);
    }

    /**
     * @param  array{portal: Portal, line: int|null, user: int}  $context
     */
    private function render(array $context, ?string $error = null, int $status = 200): Response
    {
        return response()->view('bitrix.settings', [
            'portal' => $context['portal'],
            'line' => $context['line'],
            'account' => $this->account($context),
            'token' => $this->token($context),
            'error' => $error,
            'isConfigured' => filled(config('connector.instagram.app_id'))
                && filled(config('connector.instagram.app_secret'))
                && filled(config('connector.instagram.config_id')),
            'humanAgentEnabled' => (bool) config('connector.instagram.human_agent.enabled'),
        ], $status);
    }

    /**
     * @param  array{portal: Portal, line: int|null, user: int}  $context
     */
    private function backToSettings(array $context): RedirectResponse
    {
        return redirect()->route('bitrix.settings.show', ['token' => $this->token($context)]);
    }
}
