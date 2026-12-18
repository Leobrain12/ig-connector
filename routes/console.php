<?php

use App\Models\WebhookEvent;
use Illuminate\Support\Facades\Schedule;

Schedule::command('instagram:check-access')->dailyAt('03:30')->withoutOverlapping();

Schedule::command('model:prune', ['--model' => [WebhookEvent::class]])->dailyAt('04:00');
