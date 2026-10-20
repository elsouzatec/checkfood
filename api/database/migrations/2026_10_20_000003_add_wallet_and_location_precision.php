<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * - Carteira digital do cliente liga/desliga por restaurante (conta, histórico,
 *   entrada na mesa pela conta e entrega). Ligada por padrão: é o que já roda.
 * - Ponto da entrega guarda de onde veio (GPS do aparelho ou marcado no mapa) e
 *   a precisão informada pelo aparelho — o entregador sabe o quanto confiar.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('restaurants', function (Blueprint $table) {
            $table->boolean('wallet_enabled')->default(true);
        });

        Schema::table('sessions_app', function (Blueprint $table) {
            $table->string('delivery_location_source', 10)->nullable();
            $table->unsignedSmallInteger('delivery_location_accuracy_m')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sessions_app', function (Blueprint $table) {
            $table->dropColumn(['delivery_location_source', 'delivery_location_accuracy_m']);
        });

        Schema::table('restaurants', function (Blueprint $table) {
            $table->dropColumn('wallet_enabled');
        });
    }
};
