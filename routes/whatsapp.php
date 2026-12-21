<?php

declare(strict_types=1);

use App\Http\Controllers\Whatsapp\FlowController;
use Illuminate\Support\Facades\Route;

/*
| WhatsApp forms (Flows), forwarded by QuikPair - docs/whatsapp-assistant.md.
| Outside api/v1 on purpose: Meta reads {screen, data}, not our envelope. No
| session, no CSRF; the signature is the authentication.
*/

// The certificate picture the assistant sends: QuikPair fetches it from a
// short-lived signed link, so it needs no login.
Route::get('whatsapp/certificate/{student}', App\Http\Controllers\Whatsapp\CertificateController::class)
    ->middleware(['signed:relative', 'throttle:60,1', Illuminate\Routing\Middleware\SubstituteBindings::class])
    ->name('whatsapp.certificate');

Route::middleware('throttle:240,1')->group(function (): void {
    Route::post('whatsapp/flows/register', [FlowController::class, 'register'])->name('whatsapp.flows.register');
    Route::post('whatsapp/flows/quiz', [FlowController::class, 'quiz'])->name('whatsapp.flows.quiz');
});
