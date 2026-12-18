@extends('layouts.app')

@section('title', 'Подключение Instagram')

@section('content')
    <h1>Подключение Instagram</h1>

    <div class="card">
        <p class="notice {{ $success ? 'success' : 'error' }}">{{ $message }}</p>

        @if ($messagingDisabled)
            @include('instagram.messaging-disabled')
        @endif

        @if ($success)
            <p>Закройте это окно, вернитесь в Битрикс24 и нажмите «Обновить статус».</p>
        @else
            <p>Закройте это окно и попробуйте ещё раз из настроек коннектора.</p>
        @endif

        <button class="button secondary" type="button" onclick="window.close()">Закрыть окно</button>
    </div>
@endsection
