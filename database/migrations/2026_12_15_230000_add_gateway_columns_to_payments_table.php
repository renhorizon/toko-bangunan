<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table): void {
            $table->string('proof_path', 255)->nullable()->change();
            $table->string('method', 20)->default('manual')->after('order_id');
            $table->string('gateway', 30)->nullable()->after('method');
            $table->string('gateway_order_id', 100)->nullable()->unique()->after('gateway');
            $table->string('gateway_transaction_id', 100)->nullable()->after('gateway_order_id');
            $table->string('gateway_status', 30)->nullable()->after('gateway_transaction_id');
            $table->string('snap_token', 255)->nullable()->after('gateway_status');
            $table->string('redirect_url', 500)->nullable()->after('snap_token');
            $table->unsignedBigInteger('amount')->nullable()->after('redirect_url');
            $table->dateTime('paid_at')->nullable()->after('amount');
        });

        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->dropVerifierCheck();
            DB::statement('
                ALTER TABLE payments
                ADD CONSTRAINT payments_verifier_check
                CHECK (
                    verified_by IS NULL OR verified_at IS NOT NULL
                )
            ');
        }
    }

    public function down(): void
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->dropVerifierCheck();
            DB::statement('
                ALTER TABLE payments
                ADD CONSTRAINT payments_verifier_check
                CHECK (
                    (verified_by IS NULL) = (verified_at IS NULL)
                )
            ');
        }

        Schema::table('payments', function (Blueprint $table): void {
            $table->dropUnique(['gateway_order_id']);
            $table->dropColumn([
                'method',
                'gateway',
                'gateway_order_id',
                'gateway_transaction_id',
                'gateway_status',
                'snap_token',
                'redirect_url',
                'amount',
                'paid_at',
            ]);
            $table->string('proof_path', 255)->nullable(false)->change();
        });
    }

    private function dropVerifierCheck(): void
    {
        $version = (string) DB::selectOne('SELECT VERSION() AS version')->version;

        if (str_contains($version, 'MariaDB')) {
            DB::statement('ALTER TABLE payments DROP CONSTRAINT payments_verifier_check');
        } else {
            DB::statement('ALTER TABLE payments DROP CHECK payments_verifier_check');
        }
    }
};
