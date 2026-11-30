class StationAuth {
  currentUser = null;

  constructor() {
    for (const event of ["pointerdown", "pointermove", "keydown", "touchstart"]) {
      window.addEventListener(event, () => this.lastActivity = Date.now(), { passive: true });
    }
  }

  getLockoutStatus() {
    return { isLocked: false }; // Login attempts are limited by Laravel.
  }

  async restoreSession() {
    const { user } = await stationRequest("session");
    if (!user) return false;
    this.startSession(user);
    return true;
  }

  async login(username, password, replacement) {
    const { user, password_change_required } = await stationRequest("login", { method: "POST", data: { username, password, replacement } });
    if (password_change_required) return false;
    this.startSession(user);
    await window.wrsmsDB.reload();
    return true;
  }

  startSession(user) {
    this.currentUser = user;
    this.lastActivity = Date.now();
    this.lastSessionCheck = this.lastActivity;
    clearInterval(this.timer);
    this.timer = setInterval(() => {
      if (Date.now() - this.lastActivity >= 15 * 60 * 1000) {
        this.logout("Signed out after 15 minutes of inactivity.").catch(() => this.endSession("Session expired."));
      } else if (this.lastActivity > this.lastSessionCheck) {
        this.lastSessionCheck = Date.now();
        stationRequest("session").then(({ user }) => {
          if (!user) this.endSession("Session expired.");
        }).catch(() => {});
      }
    }, 30_000);
  }

  endSession(reason) {
    this.currentUser = null;
    window.wrsmsDB.snapshot = null;
    clearInterval(this.timer);
    window.onAuthLoggedOut?.(reason);
  }

  async logout(reason) {
    await stationRequest("logout", { method: "POST", data: {} });
    this.endSession(reason);
  }

  async changePassword(current, password) {
    await stationRequest("password", { method: "POST", data: { current, password } });
  }
}

window.wrsmsAuth = new StationAuth();
