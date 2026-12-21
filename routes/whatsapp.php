<?php

declare(strict_types=1);

use App\Http\Controllers\Whatsapp\FlowController;
use Illuminate\Support\Facades\Route;

/*
| WhatsApp forms (Flows), forwarded by QuikPair - docs/whatsapp-assistant.md.
| Outside api/v1 on purpose: Meta reads {screen, data}, not our envelope. No
| session, no CSRF; the signature is the authentication.
*/

Route::middleware('throttle:240,1')->group(function (): void {
    Route::post('whatsapp/flows/register', [FlowController::class, 'register'])->name('whatsapp.flows.register');
    Route::post('whatsapp/flows/quiz', [FlowController::class, 'quiz'])->name('whatsapp.flows.quiz');
});
