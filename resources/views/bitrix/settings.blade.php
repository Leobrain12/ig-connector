@extends('layouts.app')

@section('title', 'Настройки')

@section('content')
    <h1>Instagram Direct</h1>

    @if ($error)
        <p class="notice error">{{ $error }}</p>
    @endif

    @if ($line === null)
        <div class="card">
            <p class="notice">
                Откройте эту страницу из настроек открытой линии: Контакт-центр → плитка коннектора → нужная линия.
            </p>
        </div>
    @elseif (! $isConfigured)
        <div class="card">
            <p class="notice error">
                Коннектор ещё не настроен на сервере: не заданы ключи приложения Meta
                (<code>META_APP_ID</code>, <code>META_APP_SECRET</code>, <code>META_LOGIN_CONFIG_ID</code>).
            </p>
        </div>
    @elseif ($account)
        <div class="card">
            <h2>Аккаунт подключён</h2>
            <p>
                <strong>{{ '@'.($account->username ?? $account->ig_user_id) }}</strong>
                — открытая линия №{{ $line }}
            </p>
            @if ($account->access_lost_at)
                <p class="notice error">
                    Meta больше не даёт доступ к аккаунту (замечено {{ $account->access_lost_at->format('d.m.Y') }}):
                    сообщения не приходят и не отправляются. Так бывает, когда приложение убрали из бизнес-портфолио
                    или аккаунт перенесли в другое. Отключите аккаунт и подключите его заново.
                </p>
            @elseif ($account->tokenExpiresWithin(14))
                <p class="notice">
                    Доступ действует до {{ $account->token_expires_at->format('d.m.Y') }} и сам не продлевается.
                    До этой даты отключите аккаунт и подключите его заново, иначе переписка остановится.
                </p>
            @elseif ($account->token_expires_at)
                <p class="muted">
                    Доступ действует до {{ $account->token_expires_at->format('d.m.Y') }}. Он не продлевается сам:
                    ближе к этой дате аккаунт нужно будет подключить заново.
                </p>
            @endif

            @if ($account->messaging_disabled_at && ! $account->access_lost_at)
                @include('instagram.messaging-disabled')
                <p>
                    <a class="button secondary" href="{{ route('bitrix.settings.show', ['token' => $token]) }}">Проверить снова</a>
                </p>
            @endif

            <form method="post" action="{{ route('bitrix.settings.disconnect') }}"
                  onsubmit="return confirm('Отключить аккаунт от открытой линии? Новые сообщения перестанут приходить.')">
                <input type="hidden" name="token" value="{{ $token }}">
                <button class="button danger" type="submit">Отключить аккаунт</button>
            </form>
        </div>

        <div class="card">
            <h2>Ответы из приложения Instagram</h2>
            <p>
                Если сотрудник ответил клиенту прямо в приложении Instagram, коннектор покажет этот ответ в чате
                Битрикс24 от имени выбранного сотрудника — так переписку видят все.
            </p>
            <form method="post" action="{{ route('bitrix.settings.echo-user') }}">
                <input type="hidden" name="token" value="{{ $token }}">
                <label for="echo_user_id">ID сотрудника Битрикс24</label>
                <div class="row">
                    <input id="echo_user_id" name="echo_user_id" type="number" min="1" required
                           value="{{ $account->echo_user_id }}">
                    <button class="button secondary" type="submit">Сохранить</button>
                </div>
                <p class="muted" style="margin-top: 8px">
                    ID виден в адресе профиля сотрудника: <code>/company/personal/user/<strong>ID</strong>/</code>.
                </p>
            </form>
        </div>
    @else
        <div class="card">
            <h2>Подключите аккаунт Instagram</h2>
            <p>
                Нужен профессиональный аккаунт Instagram (бизнес или автор), добавленный в бизнес-портфолио Meta.
                Вход откроется в новом окне на стороне Meta: войти можно через Instagram или Facebook,
                пароль коннектор не видит.
            </p>
            <p>
                В окне входа выберите бизнес-портфолио и отметьте один аккаунт Instagram — тот, что должен
                отвечать в этой открытой линии.
            </p>
            <div class="row">
                <a class="button" target="_blank" rel="noopener"
                   href="{{ route('instagram.oauth.start', ['state' => $token]) }}">Подключить Instagram</a>
                <a class="button secondary" href="{{ route('bitrix.settings.show', ['token' => $token]) }}">Обновить статус</a>
            </div>
            <p class="muted" style="margin-top: 12px">
                После входа вернитесь сюда и нажмите «Обновить статус».
                Не подключайте аккаунт, который уже привязан к штатному коннектору Instagram Direct: диалоги задвоятся.
            </p>
        </div>
    @endif

    <div class="card">
        <h2>Когда Instagram разрешает отвечать</h2>
        <ul>
            <li>24 часа после последнего сообщения клиента — любые ответы.</li>
            @if ($humanAgentEnabled)
                <li>До 7 дней — ответы оператора (сообщения помечаются как ответ сотрудника).</li>
            @endif
            <li>Позже — только когда клиент напишет сам. Это ограничение Instagram, обойти его нельзя.</li>
        </ul>
        <p class="muted">
            Если окно закрыто, сообщение не отправляется, а в чате появляется пояснение для оператора.
        </p>
    </div>
@endsection
