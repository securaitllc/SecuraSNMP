<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which endpoints are ours.
 *
 * There is no inventory of Massey's endpoints to compare the network against, so the
 * list is built here: an operator baselines a site (everything on it today is known)
 * and from then on judges each new arrival.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('endpoint_verdicts', function (Blueprint $table) {
            $table->id();
            $table->string('mac', 17);
            // Where the verdict holds. 0 is everywhere: a person looked at this one
            // endpoint and judged it. A site id means it was accepted in bulk when
            // that site was baselined, and that says nothing about the same address
            // turning up at another site. Not a foreign key, because 0 is not a site;
            // a deleted site leaves rows that match nothing.
            $table->unsignedBigInteger('scope_site_id')->default(0);
            // 'known' or 'unauthorized'. A string, not an enum: enum columns have
            // diverged between SQLite tests and MySQL production here before.
            $table->string('verdict', 16);
            $table->string('label')->nullable();
            $table->text('note')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->unique(['mac', 'scope_site_id']);
            $table->index('verdict');
        });

        Schema::create('endpoint_baselines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('site_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedInteger('endpoints')->default(0);
            $table->timestamp('baselined_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('endpoint_baselines');
        Schema::dropIfExists('endpoint_verdicts');
    }
};
