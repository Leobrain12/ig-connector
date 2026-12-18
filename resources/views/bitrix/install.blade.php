@extends('layouts.app')

@section('title', 'Установка')

@push('head')
    <script src="https://api.bitrix24.com/api/v1/"></script>
    <script>
        if (window.BX24) {
            BX24.init(function () {
                BX24.installFinish();
            });
        }
    </script>
@endpush

@section('content')
    <h1>Коннектор Instagram Direct установлен</h1>

    <div class="card">
        <p>Коннектор регистрируется в портале — это занимает несколько секунд.</p>
        <p>
            Дальше откройте <strong>CRM → Клиенты → Контакт-центр</strong>, выберите плитку коннектора,
            укажите открытую линию и подключите аккаунт Instagram.
        </p>
    </div>
@endsection
