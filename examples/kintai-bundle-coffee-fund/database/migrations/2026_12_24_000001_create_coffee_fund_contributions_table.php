<?php

declare(strict_types=1);

namespace kintai\Database\Migrations;

use Illuminate\Database\Schema\Blueprint;
use kintai\Contract\Database\Migration;

return new class ($this->capsule) extends Migration {
    public function up(): void
    {
        // A migration can be replayed after an uninstall, which keeps the tables: always check first.
        if ($this->schema()->hasTable('coffee_fund_contributions')) {
            return;
        }

        $this->schema()->create('coffee_fund_contributions', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('store_id');
            $table->integer('user_id');
            $table->decimal('amount', 10, 2);
            $table->string('note', 200)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index('store_id');
            $table->foreign('store_id')->references('id')->on('stores')->onDelete('cascade');
            $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
        });
    }

    public function down(): void
    {
        $this->schema()->dropIfExists('coffee_fund_contributions');
    }
};
