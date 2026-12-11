async function stationRequest(path, { method = "GET", data, binary = false } = {}) {
  const token = document.querySelector('meta[name="csrf-token"]');
  const headers = { Accept: "application/json", "X-CSRF-TOKEN": token.content };
  const form = data instanceof FormData;
  if (data && !form) headers["Content-Type"] = "application/json";
  const response = await fetch("/station/" + path, {
    method,
    headers,
    cache: "no-store",
    body: form ? data : data && JSON.stringify(data),
  });
  if (!response.ok) {
    if (response.status === 419) {
      location.reload();
      throw new Error("Your session expired.");
    }
    const problem = await response.json().catch(() => ({}));
    if (response.status === 401) window.wrsmsAuth?.endSession("Sign in to continue.");
    throw new Error(problem.message || "The Laravel station server could not complete the request.");
  }
  if (binary) return new Uint8Array(await response.arrayBuffer());
  const result = await response.json();
  if (result.token) token.content = result.token;
  return result;
}

class StationDatabase extends StationReadModel {
  constructor() {
    super();
    this.queue = Promise.resolve();
    this.keys = {
      Customers: "customer_id", Products: "product_id", Orders: "order_id",
      Order_Items: "order_item_id", Payments: "payment_id", Cash_Refunds: "refund_id",
      Customer_Account_Ledger: "entry_id", Container_Ledger: "container_entry_id",
      Inventory_Movements: "movement_id", Delivery_Riders: "rider_id",
      Delivery_Trips: "trip_id", Delivery_Trip_Orders: "trip_order_id",
      Rider_Bonus_Settings: "setting_id",
      Expenses: "expense_id", Cash_Closings: "closing_id", Audit_Logs: "log_id",
      Backup_History: "backup_id",
    };
  }

  async init() {
    // Laravel owns initialization and opens the SQLite database on the server.
  }

  async reload() {
    this.snapshot = await stationRequest("snapshot");
  }

  async getAll(table) {
    if (!this.keys[table]) throw new Error("Unknown station table: " + table);
    if (!this.snapshot) await this.reload();
    return structuredClone(this.snapshot.tables[table]);
  }

  async getById(table, id) {
    return (await this.getAll(table)).find(row => row[this.keys[table]] === Number(id));
  }

  transaction(callback) {
    const pending = this.queue.then(async () => {
      await this.reload();
      const staged = Object.create(this);
      staged.snapshot = structuredClone(this.snapshot);
      staged.changes = [];
      const result = await callback(staged);
      if (staged.changes.length) {
        this.snapshot = await stationRequest("changes", {
          method: "POST",
          data: { revision: staged.snapshot.revision, changes: staged.changes },
        });
      }
      return result;
    });
    this.queue = pending.catch(() => {});
    return pending;
  }

  async insert(table, values) {
    if (!this.changes) return this.transaction(db => db.insert(table, values));
    const key = this.keys[table];
    const id = values[key] ?? Number(this.snapshot.sequences[table] || 0) + 1;
    const row = { ...values, [key]: id };
    this.snapshot.sequences[table] = Math.max(id, this.snapshot.sequences[table] || 0);
    this.snapshot.tables[table].push(row);
    this.changes.push({ action: "insert", table, row });
    return row;
  }

  async update(table, id, row) {
    if (!this.changes) return this.transaction(db => db.update(table, id, row));
    const current = this.snapshot.tables[table].find(record => record[this.keys[table]] === Number(id));
    if (!current) return;
    Object.assign(current, row);
    this.changes.push({ action: "update", table, id: Number(id), row });
    return { ...current };
  }

  async delete(table, id) {
    if (!this.changes) return this.transaction(db => db.delete(table, id));
    this.snapshot.tables[table] = this.snapshot.tables[table].filter(row => row[this.keys[table]] !== Number(id));
    this.changes.push({ action: "delete", table, id: Number(id) });
  }

  async clearTable(table) {
    if (!this.changes) return this.transaction(db => db.clearTable(table));
    this.snapshot.tables[table] = [];
    this.changes.push({ action: "clear", table });
  }

  async exportBinary() {
    return stationRequest("sqlite", { binary: true });
  }

  async restoreFromBackup(input) {
    const binary = input instanceof ArrayBuffer;
    const form = new FormData();
    form.append("confirmed", "1");
    form.append("backup", new Blob([input]), binary ? "WRMS.sqlite" : "WRMS.json");
    await stationRequest("restore", { method: "POST", data: form });
    await this.reload();
  }
}

window.wrsmsDB = new StationDatabase();
