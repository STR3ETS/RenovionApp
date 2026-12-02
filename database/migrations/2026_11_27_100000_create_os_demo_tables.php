<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * De demo-omgeving: dezelfde staat als het echte systeem, maar in eigen
 * tabellen (os_demo_*). Een demo-account (users.demo) leest en schrijft
 * alleen daar, dus niets uit de demo kan in het echte systeem terechtkomen
 * en andersom. Zie App\Os\Space en App\Os\Demo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('os_demo_meta', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->unsignedBigInteger('rev')->default(0);
        });

        Schema::create('os_demo_changes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('rev')->index();
            $table->foreignId('user_id')->nullable()->index();
            $table->json('paths');
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('os_demo_rows', function (Blueprint $table) {
            $table->id();
            $table->string('path', 191)->unique();
            $table->string('collection', 64)->index();
            $table->longText('value')->nullable();
            $table->unsignedBigInteger('rev')->index();
            $table->foreignId('updated_by')->nullable();
            $table->timestamps();
        });

        Schema::create('os_demo_agent_runs', function (Blueprint $table) {
            $table->id();
            $table->string('signal_key', 191)->unique();
            $table->string('agent', 20);
            $table->string('skill', 60);
            $table->string('project_id', 40)->nullable();
            $table->string('run_id', 40)->nullable();
            $table->string('uitkomst', 40);
            $table->decimal('kosten', 8, 4)->default(0);
            $table->timestamps();
        });

        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'demo')) {
                $table->boolean('demo')->default(false)->index();
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('os_demo_agent_runs');
        Schema::dropIfExists('os_demo_rows');
        Schema::dropIfExists('os_demo_changes');
        Schema::dropIfExists('os_demo_meta');

        if (Schema::hasColumn('users', 'demo')) {
            Schema::table('users', fn (Blueprint $table) => $table->dropColumn('demo'));
        }
    }
};
