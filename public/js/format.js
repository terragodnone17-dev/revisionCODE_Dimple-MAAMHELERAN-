const Currency = {
  toCentavos: (pesos) => {
    if (pesos === null || pesos === undefined || isNaN(pesos)) return 0;
    return Math.round(Number(pesos) * 100);
  },
  toPesos: (centavos) => {
    if (!centavos) return 0;
    return Number(centavos) / 100;
  },
  formatPHP: (centavos) => {
    const p = Currency.toPesos(centavos);
    return '₱' + p.toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  }
};

const DateTimeUtil = {
  nowISO: () => new Date().toISOString(),
  businessDate: (value = new Date()) => {
    if (!value) return "";
    const date = new Date(value);
    if (Number.isNaN(date.getTime())) return "";
    return date.toLocaleDateString("en-CA", {
      timeZone: "Asia/Manila", year: "numeric", month: "2-digit", day: "2-digit",
    });
  },
  todayDateStr: () => {
    const d = new Date();
    const year = d.getFullYear();
    const month = String(d.getMonth() + 1).padStart(2, '0');
    const day = String(d.getDate()).padStart(2, '0');
    return `${year}-${month}-${day}`;
  },
  formatDateTime: (isoStr) => {
    if (!isoStr) return '-';
    try {
      const d = new Date(isoStr);
      return d.toLocaleString('en-PH', {
        year: 'numeric',
        month: 'short',
        day: '2-digit',
        hour: '2-digit',
        minute: '2-digit',
        second: '2-digit',
        hour12: true
      });
    } catch {
      return isoStr;
    }
  },
  formatDate: (isoOrDateStr) => {
    if (!isoOrDateStr) return '-';
    try {
      const d = new Date(isoOrDateStr);
      return d.toLocaleDateString('en-PH', { year: 'numeric', month: 'short', day: '2-digit' });
    } catch {
      return isoOrDateStr;
    }
  },
  toDateOnlyStr: (isoOrDateStr) => {
    if (!isoOrDateStr) return '';
    if (typeof isoOrDateStr === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(isoOrDateStr)) {
      return isoOrDateStr;
    }
    try {
      const d = new Date(isoOrDateStr);
      if (isNaN(d.getTime())) return String(isoOrDateStr).split('T')[0];
      const year = d.getFullYear();
      const month = String(d.getMonth() + 1).padStart(2, '0');
      const day = String(d.getDate()).padStart(2, '0');
      return `${year}-${month}-${day}`;
    } catch {
      return String(isoOrDateStr).split('T')[0];
    }
  }
};

if (typeof window !== 'undefined') {
  window.Currency = Currency;
  window.DateTimeUtil = DateTimeUtil;
}

