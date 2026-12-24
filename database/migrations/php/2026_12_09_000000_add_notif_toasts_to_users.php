<?php

declare(strict_types=1);

namespace kintai\Database\Migrations;

use Illuminate\Database\Schema\Blueprint;
use kintai\Core\Database\Migration;

/**
 * Toasts de notification : l'utilisateur peut les couper (colonne users.notif_toasts, activés par défaut).
 * La cloche reste alimentée ; seuls les pop-ups affichés à l'ouverture de l'app et au fil des sondages disparaissent.
 */
return new class ($this->capsule) extends Migration {
    public function up(): void
    {
        if (!$this->schema()->hasColumn('users', 'notif_toasts')) {
            $this->schema()->table('users', function (Blueprint $table) {
                $table->boolean('notif_toasts')->default(true);
            });
        }
    }

    public function down(): void
    {
        if ($this->schema()->hasColumn('users', 'notif_toasts')) {
            $this->schema()->table('users', function (Blueprint $table) {
                $table->dropColumn('notif_toasts');
            });
        }
    }
};
