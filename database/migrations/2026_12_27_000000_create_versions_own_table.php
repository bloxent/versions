<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('versions_own', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 40);
            $table->string('kind', 10);
            $table->json('loads');
            $table->boolean('eula');
            $table->boolean('offered');
            $table->json('versions');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('versions_own');
    }
};
