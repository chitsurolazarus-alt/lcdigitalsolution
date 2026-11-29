/* L.C API client — shared across every page.
   This replaces the Supabase JavaScript library. It offers the same small set of calls the site uses
   (supabase.from(...).select/insert/update/delete, .rpc, .auth, .storage), but talks to this website's
   own PHP API on cPanel (/api/*.php). Security is enforced on the server: logged-in admin sessions are
   an HttpOnly cookie, and public visitors can only do what api/db.php's public policy allows. */
(function () {
  "use strict";
  const API = "/api";

  async function post(path, body, isForm) {
    const opts = { method: "POST", credentials: "same-origin", headers: { "X-LC-Request": "1" } };
    if (isForm) opts.body = body;
    else { opts.headers["Content-Type"] = "application/json"; opts.body = JSON.stringify(body || {}); }
    let res, json = null;
    try { res = await fetch(API + path, opts); } catch (e) { return { data: null, error: { message: "Network error — check your connection." } }; }
    try { json = await res.json(); } catch (e) {}
    if (!res.ok || (json && json.error && typeof json.error === "string")) {
      return { data: null, error: { message: (json && json.error) || `Request failed (${res.status})`, status: res.status }, status: res.status };
    }
    return { data: json ? json.data : null, error: json && json.error ? json.error : null, count: json ? json.count : undefined, raw: json, status: res.status };
  }

  /* ---------------- query builder (thenable, like supabase-js) ---------------- */
  class Query {
    constructor(table) { this.q = { table, action: "select", filters: [], or: [], order: [] }; }
    _f(col, op, val) { this.q.filters.push([col, op, val]); return this; }
    select(columns, opts) {
      if (this.q.action === "select") this.q.columns = columns || "*";
      else { this.q.returning = true; this.q.columns = columns || "*"; }
      if (opts && opts.count) this.q.count = opts.count;
      if (opts && opts.head) this.q.head = true;
      return this;
    }
    insert(values) { this.q.action = "insert"; this.q.values = values; return this; }
    upsert(values, opts) { this.q.action = "upsert"; this.q.values = values; if (opts && opts.onConflict) this.q.onConflict = opts.onConflict; return this; }
    update(values) { this.q.action = "update"; this.q.values = values; return this; }
    delete() { this.q.action = "delete"; return this; }
    eq(c, v) { return this._f(c, "eq", v); }
    neq(c, v) { return this._f(c, "neq", v); }
    gt(c, v) { return this._f(c, "gt", v); }
    gte(c, v) { return this._f(c, "gte", v); }
    lt(c, v) { return this._f(c, "lt", v); }
    lte(c, v) { return this._f(c, "lte", v); }
    in(c, v) { return this._f(c, "in", v); }
    is(c, v) { return this._f(c, "is", v); }
    like(c, v) { return this._f(c, "like", v); }
    ilike(c, v) { return this._f(c, "ilike", v); }
    not(c, op, v) { return this._f(c, "not." + op, v); }
    match(obj) { Object.entries(obj || {}).forEach(([k, v]) => this.eq(k, v)); return this; }
    or(expr) { this.q.or.push(expr); return this; }
    order(col, opts) { const asc = !(opts && opts.ascending === false); this.q.order.push([col, asc, opts && "nullsFirst" in opts ? !!opts.nullsFirst : !asc]); return this; }
    limit(n) { this.q.limit = n; return this; }
    range(from, to) { this.q.offset = from; this.q.limit = to - from + 1; return this; }
    single() { this.q.single = true; return this; }
    maybeSingle() { this.q.maybeSingle = true; return this; }
    then(resolve, reject) { return post("/db.php", this.q).then(resolve, reject); }
    catch(fn) { return this.then(null, fn); }
  }

  /* ---------------- auth ---------------- */
  let sessionCache = null;
  const auth = {
    async getSession() {
      if (sessionCache) return { data: { session: sessionCache }, error: null };
      try {
        const r = await fetch(API + "/auth.php?action=session", { credentials: "same-origin", headers: { "X-LC-Request": "1" } });
        const j = await r.json();
        sessionCache = j && j.user ? { user: j.user, access_token: "cookie" } : null;
        return { data: { session: sessionCache }, error: null };
      } catch (e) { return { data: { session: null }, error: { message: "Couldn't check your session." } }; }
    },
    async getUser() { const { data } = await auth.getSession(); return { data: { user: data.session ? data.session.user : null }, error: null }; },
    async signInWithPassword({ email, password }) {
      const r = await fetch(API + "/auth.php?action=login", { method: "POST", credentials: "same-origin", headers: { "Content-Type": "application/json", "X-LC-Request": "1" }, body: JSON.stringify({ email, password }) });
      let j = {}; try { j = await r.json(); } catch (e) {}
      if (!r.ok || !j.user) return { data: { session: null, user: null }, error: { message: j.error || "Sign-in failed." } };
      sessionCache = { user: j.user, access_token: "cookie" };
      return { data: { session: sessionCache, user: j.user }, error: null };
    },
    async signUp() { return { data: null, error: { message: "Sign-up is disabled. Ask the site owner for access." } }; },
    async signOut() { sessionCache = null; await post("/auth.php?action=logout", {}); return { error: null }; },
    async changePassword(current, next) { const r = await post("/auth.php?action=password", { current, new: next }); return r.error ? r : { data: true, error: null }; },
    onAuthStateChange() { return { data: { subscription: { unsubscribe() {} } } }; },
  };

  /* ---------------- storage ---------------- */
  const renamed = {};
  const storage = {
    from(bucket) {
      return {
        async upload(path, file, opts) {
          const fd = new FormData();
          fd.append("bucket", bucket); fd.append("path", path); fd.append("upsert", opts && opts.upsert ? "true" : "false"); fd.append("file", file);
          const r = await post("/storage.php?action=upload", fd, true);
          if (r.data && r.data.path && r.data.path !== path) renamed[bucket + "/" + path] = r.data.path;
          return r;
        },
        getPublicUrl(path) { return { data: { publicUrl: location.origin + "/uploads/" + bucket + "/" + String(renamed[bucket + "/" + path] || path).replace(/^\/+/, "") } }; },
        createSignedUrl(path, expiresIn) { return post("/storage.php?action=sign", { bucket, path, expiresIn }).then((r) => (r.data ? { data: { signedUrl: location.origin + r.data.signedUrl }, error: null } : r)); },
        remove(paths) { return post("/storage.php?action=remove", { bucket, paths }); },
      };
    },
  };

  window.supabase = {
    from: (t) => new Query(t),
    rpc: (fn, args) => post("/rpc.php", { fn, args: args || {} }),
    auth, storage,
    functions: { invoke: (name, opts) => post("/fn.php?name=" + encodeURIComponent(name), (opts && opts.body) || {}).then((r) => ({ data: r.raw && !r.error ? r.raw : null, error: r.error })) },
  };
})();
const supabase = window.supabase;

/* Kept for older code that still refers to these names. */
const SUPABASE_URL = location.origin;
const SUPABASE_ANON_KEY = "";
const FUNCTIONS_URL = "/api/fn.php?name=";

/* ---------- Paystack (PUBLIC key only — the secret key lives in lc-app/config.php on the server) ----------
   Only used to detect Test vs Live mode for the "TEST MODE" banner. */
const PAYSTACK_PUBLIC_KEY = "pk_live_ec3de1732a73d2bfce2492ae193186dd24a67b3f";
const PAYSTACK_MODE = /^pk_live_/.test(PAYSTACK_PUBLIC_KEY) ? "live" : "test";
