<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public $withinTransaction = false;

    public function up(): void
    {
        DB::statement('PRAGMA foreign_keys = OFF');
        try {
            DB::transaction(function () {
                $definition = DB::selectOne("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'Orders'")->sql;
                $definition = preg_replace('/^CREATE TABLE (?:IF NOT EXISTS )?"?Orders"?/i', 'CREATE TABLE Orders_v12', $definition);
                $definition = preg_replace('/CHECK\(order_status IN \([^)]*\)\)/', "CHECK(order_status IN ('pending','preparing','dispatched','delivered','completed','cancelled','voided'))", $definition);
                $definition = preg_replace('/CHECK\(payment_status IN \([^)]*\)\)/', "CHECK(payment_status IN ('unpaid_pending_cod','paid_cash','refunded','voided'))", $definition);
                DB::statement($definition);
                DB::statement(<<<'SQL'
                    INSERT INTO Orders_v12 (order_id, order_number, customer_id, order_type, order_status, payment_status,
                        subtotal, discount, discount_reason, delivery_fee, total_amount, created_at, notes)
                    SELECT order_id, order_number, customer_id, order_type,
                        CASE WHEN order_status = 'Cancelled' AND EXISTS (
                            SELECT 1 FROM Audit_Logs WHERE entity_name = 'Orders' AND record_id = Orders.order_number
                            AND (action_type = 'ORDER_VOID' OR (action_type = 'ORDER_CANCEL' AND json_valid(before_summary)
                                AND json_extract(before_summary, '$.status') = 'Completed'))
                        ) THEN 'voided' ELSE lower(order_status) END,
                        CASE WHEN order_status = 'Cancelled' THEN 'voided'
                            WHEN payment_status = 'Paid' THEN 'paid_cash' ELSE 'unpaid_pending_cod' END,
                        subtotal, discount, discount_reason, delivery_fee, total_amount, created_at, notes FROM Orders
                    SQL);
                DB::statement('DROP TABLE Orders');
                DB::statement('ALTER TABLE Orders_v12 RENAME TO Orders');
                DB::statement('CREATE INDEX idx_orders_customer ON Orders(customer_id)');
                if (DB::select('PRAGMA foreign_key_check')) {
                    throw new RuntimeException('Order status migration would break historical references.');
                }
            });
        } finally {
            DB::statement('PRAGMA foreign_keys = ON');
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Restore the pre-migration backup to return to the legacy order states.');
    }
};
