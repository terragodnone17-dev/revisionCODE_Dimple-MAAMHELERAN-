<?php

namespace App\Models;

use Illuminate\Support\Facades\DB;

final class StationData
{
    public const KEYS = [
        'Customers' => 'customer_id',
        'Products' => 'product_id',
        'Orders' => 'order_id',
        'Order_Items' => 'order_item_id',
        'Payments' => 'payment_id',
        'Cash_Refunds' => 'refund_id',
        'Customer_Account_Ledger' => 'entry_id',
        'Container_Ledger' => 'container_entry_id',
        'Inventory_Movements' => 'movement_id',
        'Delivery_Riders' => 'rider_id',
        'Rider_Bonus_Settings' => 'setting_id',
        'Delivery_Trips' => 'trip_id',
        'Delivery_Trip_Orders' => 'trip_order_id',
        'Expenses' => 'expense_id',
        'Cash_Closings' => 'closing_id',
        'Audit_Logs' => 'log_id',
        'Backup_History' => 'backup_id',
    ];

    public function snapshot(): array
    {
        $tables = [];
        foreach (self::KEYS as $table => $key) {
            $tables[$table] = DB::table($table)->orderBy($key)->get()->all();
        }

        $sequences = DB::table('sqlite_sequence')->whereIn('name', array_keys($tables))
            ->orderBy('name')->pluck('seq', 'name')->all();

        return [
            'tables' => $tables,
            'sequences' => (object) $sequences,
            'revision' => hash('sha256', json_encode([$tables, $sequences], JSON_THROW_ON_ERROR)),
        ];
    }

    public function audit(string $action, string $entity, string $record, string $reason): void
    {
        DB::table('Audit_Logs')->insert([
            'admin_id' => 1,
            'action_type' => $action,
            'entity_name' => $entity,
            'record_id' => $record,
            'reason' => $reason,
            'created_at' => now()->toISOString(),
        ]);
    }

    public function columns(string $table): array
    {
        return array_column(DB::select('PRAGMA table_info("'.$table.'")'), 'name');
    }

    public function apply(array $change, int $adminId): void
    {
        $table = $change['table'] ?? '';
        abort_unless(is_string($table) && isset(self::KEYS[$table]), 422, 'Unknown station table.');
        $key = self::KEYS[$table];
        $action = $change['action'] ?? '';
        $row = $change['row'] ?? [];
        abort_unless(is_array($row) && !array_diff(array_keys($row), $this->columns($table)), 422, 'Invalid record fields.');
        abort_if($table === 'Audit_Logs' && $action !== 'insert', 422, 'Audit entries are read-only.');
        abort_if(in_array($table, ['Products', 'Customers', 'Orders', 'Order_Items', 'Payments', 'Inventory_Movements', 'Container_Ledger'], true)
            && $action === 'delete', 422, 'This record must be retained for station history.');
        abort_if($table === 'Customer_Account_Ledger', 422, 'Customer credit workflows are disabled.');
        abort_if($table === 'Payments' && $action !== 'insert', 422, 'Record a cash correction instead of changing a payment.');
        abort_if($table === 'Customers' && array_key_exists('credit_limit', $row),
            422, 'Credit limits are disabled.');

        if ($table === 'Cash_Closings' && in_array($action, ['insert', 'update'], true)) {
            $row['account_collections'] = 0;
        }

        $query = DB::table($table);
        if ($table === 'Products') {
            foreach (['unit_price', 'minimum_stock'] as $field) {
                if (array_key_exists($field, $row)) {
                    abort_unless(is_int($row[$field]) && $row[$field] >= 0, 422, 'Price and minimum stock must be non-negative.');
                }
            }
        }
        if ($table === 'Rider_Bonus_Settings') {
            abort_unless($action === 'insert' && is_int($row['target_qty'] ?? null)
                && $row['target_qty'] >= 1 && $row['target_qty'] <= 1000000
                && is_int($row['rate_centavos'] ?? null)
                && $row['rate_centavos'] >= 0 && $row['rate_centavos'] <= 1000000,
                422, 'Enter a valid delivery quantity and bonus rate.');
            unset($row['cap_qty']);
        }
        if ($table === 'Delivery_Trips') {
            abort_if(array_intersect(array_keys($row), ['bonus_date', 'bonus_target_qty', 'bonus_rate_centavos', 'bonus_cap_qty']),
                422, 'Trip bonus settings are assigned during reconciliation.');
            if ($action === 'update' && ($row['trip_status'] ?? null) === 'reconciled') {
                $trip = $query->clone()->where($key, $change['id'] ?? null)->first();
                abort_unless($trip && $trip->trip_status === 'dispatched', 422, 'This trip has already been closed.');
                $date = now('Asia/Manila')->toDateString();
                $dailyRule = $query->clone()->where('rider_id', $trip->rider_id)->where('bonus_date', $date)
                    ->orderBy('trip_id')->first();
                $settings = DB::table('Rider_Bonus_Settings')->latest('setting_id')->first();
                $row['bonus_date'] = $date;
                $row['bonus_target_qty'] = $dailyRule->bonus_target_qty ?? $settings->target_qty ?? 20;
                $row['bonus_rate_centavos'] = $dailyRule->bonus_rate_centavos ?? $settings->rate_centavos ?? 500;
            }
        }
        if ($action === 'insert') {
            abort_unless(isset($row[$key]) && is_int($row[$key]) && $row[$key] > 0, 422, 'Record ID is required.');
            if (in_array($table, ['Audit_Logs', 'Inventory_Movements'], true)) {
                $row['admin_id'] = $adminId;
            }
            if ($table === 'Orders') {
                abort_unless(($row['payment_status'] ?? null) === 'paid_cash' ||
                    (($row['payment_status'] ?? null) === 'unpaid_pending_cod' && ($row['order_type'] ?? null) === 'Delivery'),
                    422, 'Use cash or delivery COD for new orders.');
            }
            if ($table === 'Cash_Refunds') {
                $amount = $row['amount'] ?? null;
                abort_unless(is_int($amount) && $amount > 0, 422, 'Enter a positive cash refund.');
                $orderId = $row['order_id'] ?? null;
                $paymentId = $row['payment_id'] ?? null;
                $cashReceipts = DB::table('Payments')->whereIn('transaction_type', ['cash_sale', 'delivery_cod']);
                if ($paymentId !== null) {
                    $payment = $cashReceipts->clone()->where('payment_id', $paymentId)->first();
                    abort_unless($payment && $payment->order_id === $orderId, 422, 'Select the original cash receipt for this refund.');
                    $paidBack = $query->clone()->where('payment_id', $paymentId)->sum('amount');
                    abort_if($amount > $payment->amount - $paidBack, 422, 'The refund exceeds the cash remaining on this receipt.');
                }
                if ($orderId !== null) {
                    $collected = $cashReceipts->where('order_id', $orderId)->sum('amount');
                    $paidBack = $query->clone()->where('order_id', $orderId)->sum('amount');
                    abort_if($amount > $collected - $paidBack, 422, 'The refund exceeds the cash remaining on this order.');
                }
            }
            if ($table === 'Payments') {
                abort_if(in_array($row['transaction_type'] ?? null, ['account_collection', 'container_deposit'], true),
                    422, 'Credit collections and unverified deposits are disabled.');
                $amount = $row['amount'] ?? null;
                $tendered = $row['cash_tendered'] ?? null;
                $changeDue = $row['change_due'] ?? 0;
                abort_unless(is_int($amount) && is_int($tendered) && is_int($changeDue)
                    && $amount >= 0 && $tendered >= $amount && $changeDue === $tendered - $amount,
                    422, 'Enter valid cash tendered and change amounts.');
                if (($row['transaction_type'] ?? null) === 'delivery_cod' && isset($row['order_id'])) {
                    $order = DB::table('Orders')->where('order_id', $row['order_id'])->first();
                    abort_unless($order && $order->order_type === 'Delivery' &&
                        !in_array($order->order_status, ['cancelled', 'voided'], true),
                        422, 'Select an eligible delivery order.');
                    $alreadyCollected = $query->clone()->where('order_id', $row['order_id'])
                        ->whereIn('transaction_type', ['cash_sale', 'delivery_cod'])->sum('amount');
                    abort_if($amount > $order->total_amount - $alreadyCollected,
                        422, 'The cash received exceeds the remaining COD balance.');
                }
            }
            if ($table === 'Order_Items') {
                if (($row['swap_type'] ?? null) === 'new_purchase') {
                    $row['swap_type'] = 'purchase_new';
                }
                abort_unless(is_int($row['quantity'] ?? null) && $row['quantity'] > 0,
                    422, 'Order quantity must be a positive whole number.');
                $price = $row['unit_price_at_sale'] ?? null;
                abort_unless(is_int($price) && $price >= 0 && ($row['line_total'] ?? null) === $price * $row['quantity'],
                    422, 'The order line price or total is invalid.');
                abort_if(($row['swap_type'] ?? null) === 'borrow_deposit', 422, 'New container deposits are disabled.');
                if (!empty($row['issues_station_container'])) {
                    $order = DB::table('Orders')->where('order_id', $row['order_id'] ?? null)->first();
                    $product = DB::table('Products')->where('product_id', $row['product_id'] ?? null)->first();
                    abort_unless($row['issues_station_container'] === 1 && $order?->customer_id
                        && $product?->category === 'Refill' && ($row['swap_type'] ?? null) === 'no_container',
                        422, 'A station container requires a refill and a registered customer.');
                }
            }
            if ($table === 'Container_Ledger' && ($row['movement_type'] ?? null) === 'return_received') {
                $customerId = $row['customer_id'] ?? null;
                $returned = $row['qty_returned'] ?? null;
                abort_unless(is_int($customerId) && $customerId > 0 && is_int($returned) && $returned > 0
                    && ($row['qty_issued'] ?? null) === 0, 422, 'Enter a valid customer container return.');
                $held = $query->clone()->where('customer_id', $customerId)
                    ->selectRaw('COALESCE(SUM(qty_issued - qty_returned), 0) AS held')->value('held');
                abort_if($returned > $held, 422, 'A customer return cannot exceed their Containers Held balance.');
            }
            if ($table === 'Inventory_Movements') {
                $productId = $row['product_id'] ?? null;
                $quantity = $row['quantity'] ?? null;
                abort_unless(is_int($productId) && is_int($quantity) && $quantity > 0, 422, 'Enter a positive whole stock quantity.');
                abort_unless(is_string($row['reason'] ?? null) && trim($row['reason']) !== '', 422, 'Enter a stock movement reason.');
                if (in_array($row['movement_type'] ?? null, ['production_refill', 'empty_manual_sub'], true)) {
                    $deliveryOrders = DB::table('Orders')->select('order_id')->where('order_type', 'Delivery');
                    $walkInSwaps = DB::table('Container_Ledger')->where('movement_type', 'swap_1to1')
                        ->where(fn ($swaps) => $swaps->whereNull('order_id')->orWhereNotIn('order_id', $deliveryOrders))
                        ->sum('qty_returned');
                    $returned = $walkInSwaps + DB::table('Container_Ledger')->where('movement_type', 'return_received')->sum('qty_returned');
                    $reversed = DB::table('Container_Ledger')->where('movement_type', 'manual_adjustment')
                        ->whereNotIn('order_id', $deliveryOrders)->sum('qty_issued');
                    $damaged = DB::table('Container_Ledger')->where('movement_type', 'damaged')->selectRaw('COALESCE(SUM(CASE WHEN qty_returned > 0 THEN qty_returned ELSE 1 END), 0) AS units')->value('units');
                    $added = $query->clone()->whereIn('movement_type', ['empty_return', 'empty_manual_add'])->sum('quantity');
                    $used = $query->clone()->whereIn('movement_type', ['production_refill', 'empty_manual_sub'])->sum('quantity');
                    abort_if($quantity > $returned + $added - $reversed - $damaged - $used,
                        422, 'There are not enough empty containers for this movement.');
                }
            }
            if ($table === 'Inventory_Movements' &&
                in_array($row['movement_type'] ?? null, ['sale_deduction', 'manual_add', 'manual_subtract', 'damage', 'loss', 'production_refill'], true)) {
                $product = DB::table('Products')->where('product_id', $productId)->first();
                $type = $row['movement_type'];
                $reversal = $type === 'manual_add' && !empty($row['related_order_id']);
                abort_unless($product && ($reversal || ($product->is_active && $product->tracks_stock)),
                    422, 'The stock item is unavailable.');
                abort_if($type === 'production_refill' && $product->category !== 'Refill', 422, 'Select a refill product.');
                $stock = DB::table('Inventory_Movements')->where('product_id', $productId)->selectRaw(
                    "COALESCE(SUM(CASE
                        WHEN movement_type IN ('production_refill', 'initial_stock', 'manual_add', 'customer_return') THEN quantity
                        WHEN movement_type IN ('sale_deduction', 'damage', 'loss', 'manual_subtract') THEN -quantity
                        ELSE 0 END), 0) AS units"
                )->first()->units;
                $delta = in_array($type, ['manual_add', 'production_refill'], true) ? $quantity : -$quantity;
                abort_if($stock + $delta < 0, 422, 'Insufficient stock for '.$product->name.'.');
                $row['previous_qty'] = (int) $stock;
                $row['adjusted_qty'] = $delta;
                $row['new_qty'] = $stock + $delta;
            }
            $query->insert($row);
            return;
        }
        if ($action === 'clear') {
            abort(422, 'Station history cannot be cleared.');
        }

        $id = $change['id'] ?? null;
        abort_unless(is_int($id) && $id > 0 && in_array($action, ['update', 'delete'], true), 422, 'Invalid record operation.');
        $query->where($key, $id);
        if ($action === 'delete') {
            $query->delete();
        } else {
            abort_if(isset($row[$key]), 422, 'Record IDs cannot be changed.');
            $query->update($row);
        }
    }
}
