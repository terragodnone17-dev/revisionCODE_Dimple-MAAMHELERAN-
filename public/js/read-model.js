class StationReadModel {
  async logAudit(actionType, entityName, recordId, reason, beforeSummary = '', afterSummary = '', adminId = 1) {
    return await this.insert('Audit_Logs', {
      admin_id: adminId,
      action_type: actionType,
      entity_name: entityName,
      record_id: recordId ? String(recordId) : 'N/A',
      reason: reason || 'Routine system operation',
      before_summary: typeof beforeSummary === 'object' ? JSON.stringify(beforeSummary) : String(beforeSummary),
      after_summary: typeof afterSummary === 'object' ? JSON.stringify(afterSummary) : String(afterSummary),
      created_at: DateTimeUtil.nowISO()
    });
  }

  // Stock & Inventory Calculations
  async getProductStock(productId) {
    const movements = await this.getAll('Inventory_Movements');
    const pMovements = movements.filter(m => Number(m.product_id) === Number(productId));
    let stock = 0;
    for (const m of pMovements) {
      if (['production_refill', 'initial_stock', 'manual_add', 'customer_return'].includes(m.movement_type)) {
        stock += Number(m.quantity);
      } else if (['sale_deduction', 'damage', 'loss', 'manual_subtract'].includes(m.movement_type)) {
        stock -= Number(m.quantity);
      }
    }
    return stock;
  }

  async getContainerStats() {
    const cLedger = await this.getAll('Container_Ledger');
    const pList = await this.getAll('Products');
    const movements = await this.getAll('Inventory_Movements');
    const deliveryOrders = new Set((await this.getAll('Orders'))
      .filter(order => order.order_type === 'Delivery').map(order => order.order_id));
    const reconciledTrips = (await this.getAll('Delivery_Trips'))
      .filter(trip => trip.trip_status === 'reconciled');
    const tripUnreturned = reconciledTrips.reduce((sum, trip) => sum + Number(trip.unreturned_containers ?? 0), 0);

    let customerHeld = 0;
    const customers = await this.getAll('Customers');
    for (const c of customers) {
      customerHeld += await this.getCustomerContainerBalance(c.customer_id);
    }
    const unassignedRows = cLedger.filter(l => !l.customer_id);
    for (const row of unassignedRows) {
      customerHeld += (Number(row.qty_issued) || 0) - (Number(row.qty_returned) || 0);
    }

    let emptyAtStation = 0;
    let damaged = reconciledTrips.reduce((sum, trip) => sum + Number(trip.damaged_containers ?? 0), 0);
    let lost = 0;
    for (const row of cLedger) {
      if ((row.movement_type === 'swap_1to1' && !deliveryOrders.has(row.order_id)) || row.movement_type === 'return_received') {
        emptyAtStation += Number(row.qty_returned || 0);
      }
      if (row.movement_type === 'manual_adjustment' && row.order_id && !deliveryOrders.has(row.order_id)) {
        emptyAtStation -= Number(row.qty_issued || 0);
      }
      if (row.movement_type === 'damaged') {
        const quantity = Number(row.qty_returned || 1);
        damaged += quantity;
        emptyAtStation -= quantity;
      }
    }

    for (const m of movements) {
      if (m.movement_type === 'production_refill') {
        emptyAtStation -= Number(m.quantity);
      } else if (m.movement_type === 'empty_return' || m.movement_type === 'empty_manual_add') {
        emptyAtStation += Number(m.quantity);
      } else if (m.movement_type === 'empty_manual_sub') {
        emptyAtStation -= Number(m.quantity);
      } else if (m.movement_type === 'container_damage') {
        damaged += Number(m.quantity);
      } else if (m.movement_type === 'damage' || m.movement_type === 'loss') {
        const product = pList.find(p => p.product_id === m.product_id);
        if (product?.category?.toLowerCase() === 'refill') {
          if (m.movement_type === 'damage') damaged += Number(m.quantity);
          else lost += Number(m.quantity);
        }
      } else if (m.movement_type === 'damage_reversal') {
        damaged = Math.max(0, damaged - Number(m.quantity));
      }
    }

    let filledAvailable = 0;
    for (const p of pList) {
      if ((p.category || '').toLowerCase() === 'refill' && (p.tracks_stock == 1 || p.tracks_stock === true)) {
        filledAvailable += await this.getProductStock(p.product_id);
      }
    }

    return {
      filledAvailable,
      emptyAtStation: Math.max(0, emptyAtStation),
      customerHeld: Math.max(0, customerHeld),
      damaged,
      tripUnreturned,
      lost,
      damagedLost: damaged + lost
    };
  }

  async getCustomerBalance(customerId) {
    if (!customerId) return 0;
    const ledger = await this.getAll('Customer_Account_Ledger');
    const rows = ledger.filter(l => Number(l.customer_id) === Number(customerId));
    let balance = 0;
    for (const r of rows) {
      balance += (Number(r.debit_amount) || 0) - (Number(r.credit_amount) || 0);
    }
    return balance;
  }

  async getCustomerContainerBalance(customerId) {
    if (!customerId) return 0;
    const ledger = await this.getAll('Container_Ledger');
    const rows = ledger.filter(l => Number(l.customer_id) === Number(customerId));
    let held = 0;
    for (const r of rows) {
      held += (Number(r.qty_issued) || 0) - (Number(r.qty_returned) || 0);
    }
    return held;
  }

  async getOutstandingContainerIssues(customerId) {
    const ledger = await this.getAll('Container_Ledger');
    const outstanding = new Map();
    for (const entry of ledger) {
      if (entry.customer_id !== customerId) continue;
      const change = entry.qty_issued - entry.qty_returned;
      if (change > 0) {
        outstanding.set(entry.container_entry_id, change);
        continue;
      }
      if (change === 0) continue;

      // Refund reversals refer to one issue. Unattributed returns settle the oldest issue first.
      const reversal = entry.movement_type === 'manual_adjustment'
        && entry.order_id && /^Reversal of container entry #(\d+):/.exec(entry.notes ?? '');
      if (reversal) {
        const issueId = Number(reversal[1]);
        const remaining = (outstanding.get(issueId) ?? 0) + change;
        if (remaining > 0) outstanding.set(issueId, remaining);
        else outstanding.delete(issueId);
        continue;
      }

      let returned = -change;
      for (const [issueId, remaining] of outstanding) {
        const settled = Math.min(remaining, returned);
        if (settled === remaining) outstanding.delete(issueId);
        else outstanding.set(issueId, remaining - settled);
        returned -= settled;
        if (returned === 0) break;
      }
    }
    return outstanding;
  }

  async generateOrderNumber() {
    const orders = await this.getAll('Orders');
    const today = new Date();
    const ymd = today.getFullYear().toString() +
      String(today.getMonth() + 1).padStart(2, '0') +
      String(today.getDate()).padStart(2, '0');
    const prefix = `ORD-${ymd}-`;

    const existingNums = new Set(orders.map(o => o.order_number));
    let maxSeq = 0;
    for (const o of orders) {
      if (o.order_number && o.order_number.startsWith(prefix)) {
        const tail = o.order_number.slice(prefix.length);
        const parsed = parseInt(tail, 10);
        if (!isNaN(parsed) && parsed > maxSeq) {
          maxSeq = parsed;
        }
      }
    }

    let nextSeq = maxSeq + 1;
    let candidate = `${prefix}${String(nextSeq).padStart(3, '0')}`;
    while (existingNums.has(candidate)) {
      nextSeq++;
      candidate = `${prefix}${String(nextSeq).padStart(3, '0')}`;
    }
    return candidate;
  }

}
