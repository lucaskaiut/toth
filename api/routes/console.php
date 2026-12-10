<?php

use App\Modules\FollowUp\Domain\Services\FollowUpService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('followups:dispatch', function (FollowUpService $followUpService) {
    $sent = $followUpService->dispatchDue();
    $this->info("Follow-ups enviados: {$sent}");
})->purpose('Envia follow-ups automáticos vencidos (D+1/D+3)');

Schedule::command('followups:dispatch')->everyFiveMinutes()->withoutOverlapping();
