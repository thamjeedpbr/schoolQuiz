<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Cloud buckets uploads can be kept in - see docs/uploads-and-storage.md. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('storage_connections', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 100);
            $table->string('provider', 20);
            $table->string('bucket', 100);
            $table->string('region', 50);
            $table->string('endpoint')->nullable();
            $table->string('folder', 100)->nullable();
            // Set = anyone can open its files (pictures); null = private files only.
            $table->string('public_url')->nullable();
            // Encrypted at rest.
            $table->text('access_key');
            $table->text('secret_key');
            $table->timestamp('checked_at')->nullable();
            $table->string('last_error', 500)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('storage_connections');
    }
};
