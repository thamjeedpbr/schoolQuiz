<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which layout of the WhatsApp sign-up form Meta holds.
 *
 * Meta keeps its own copy of the form, made when the panel sets it up, and an
 * answer must fit the copy it is sent to. Version 2 adds the exam dropdown
 * (RegistrationForm::VERSION). A form set up before it - null here - keeps
 * getting answers in its first shape, and while it is the one at Meta, a
 * sign-up that needs the exam question runs in the chat instead.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quikpair_connections', function (Blueprint $table): void {
            $table->unsignedTinyInteger('register_flow_version')->nullable()->after('register_meta_flow_id');
        });
    }

    public function down(): void
    {
        Schema::table('quikpair_connections', function (Blueprint $table): void {
            $table->dropColumn('register_flow_version');
        });
    }
};
