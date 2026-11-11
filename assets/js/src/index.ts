/**
 * Caltrixio browser SDK.
 *
 *   <script src=".../caltrixio.js" data-key="pk_..." data-endpoint="https://api.caltrixio.com" async></script>
 *   caltrixio.identify({ email: "dana@harborpine.com" });
 *   caltrixio.track("Viewed Product", { name: "Waxed Canvas Tote", price: 68 });
 *
 * Calls made before the script loads can be queued: window._cx = window._cx || []; _cx.push(["track", ...]).
 * Only a public key belongs here; it can send browser events but never orders or consent.
 */

import { loadForms } from "./forms";
import { loadReviews } from "./reviews";

type Props = Record<string, unknown>;

type Profile = {
  email?: string;
  phone?: string;
  external_id?: string;
  first_name?: string;
  last_name?: string;
  properties?: Props;
  // Linked by a click on an email link: Caltrixio knows who this browser is, the page doesn't.
  linked?: boolean;
};

type Config = { key: string; endpoint: string };

const COOKIE = "cx_aid";
const IDENTITY_KEY = "cx_identity";
const SESSION_KEY = "cx_active";
const SESSION_MS = 30 * 60 * 1000;

let config: Config | null = null;
let disabled = false;

function storage(kind: "localStorage" | "sessionStorage"): Storage | null {
  try {
    return window[kind];
  } catch {
    return null;
  }
}

function uuid(): string {
  if (window.crypto && "randomUUID" in window.crypto) return window.crypto.randomUUID();
  return "xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx".replace(/[xy]/g, (c) => {
    const r = (Math.random() * 16) | 0;
    return (c === "x" ? r : (r & 0x3) | 0x8).toString(16);
  });
}

/** First-party cookie so the store's server (WooCommerce plugin) can read the same id. */
export function anonymousId(): string {
  const match = document.cookie.match(new RegExp("(?:^|; )" + COOKIE + "=([^;]+)"));
  if (match) return decodeURIComponent(match[1]);
  const id = uuid();
  const secure = location.protocol === "https:" ? "; Secure" : "";
  document.cookie = `${COOKIE}=${id}; Path=/; Max-Age=${60 * 60 * 24 * 365}; SameSite=Lax${secure}`;
  return id;
}

function knownIdentity(): Profile {
  try {
    return JSON.parse(storage("localStorage")?.getItem(IDENTITY_KEY) || "{}");
  } catch {
    return {};
  }
}

function remember(p: Profile) {
  const keep: Profile = { ...knownIdentity() };
  if (p.email) keep.email = p.email;
  if (p.external_id) keep.external_id = p.external_id;
  if (p.phone) keep.phone = p.phone;
  if (p.linked) keep.linked = true;
  try {
    storage("localStorage")?.setItem(IDENTITY_KEY, JSON.stringify(keep));
  } catch {
    /* storage blocked: the cookie id still links events */
  }
}

function send(path: string, payload: Props) {
  if (!config || disabled) return;
  // text/plain keeps this a "simple" request: no CORS preflight, works with sendBeacon.
  const body = JSON.stringify({ ...payload, key: config.key });
  const url = config.endpoint.replace(/\/$/, "") + path;
  try {
    fetch(url, { method: "POST", body, keepalive: true, headers: { "Content-Type": "text/plain" } }).catch(() => {
      navigator.sendBeacon?.(url, body);
    });
  } catch {
    navigator.sendBeacon?.(url, body);
  }
}

function profileFor(extra?: Profile): Profile & { anonymous_id: string } {
  const p = { ...knownIdentity(), ...extra, anonymous_id: anonymousId() };
  delete p.linked; // a local marker, not something the API knows
  return p;
}

/**
 * A click on an email link to the store arrives with ?_cxt=<token> (an hour-long token from
 * Caltrixio's click redirect). Trade it for linking this browser to the recipient, and take
 * it out of the address bar so it isn't bookmarked or shared.
 */
function identifyFromClick() {
  let token = "";
  try {
    const url = new URL(location.href);
    token = url.searchParams.get("_cxt") || "";
    if (!token) return;
    url.searchParams.delete("_cxt");
    history.replaceState(history.state, "", url.pathname + url.search + url.hash);
  } catch {
    return;
  }
  // With Global Privacy Control the code still leaves the address bar, but nothing is linked.
  if (disabled || token.length > 2000) return;
  send("/v1/identify/click", { token, anonymous_id: anonymousId() });
  remember({ linked: true });
}

export function identify(profile: Profile) {
  if (!profile || typeof profile !== "object") return;
  remember(profile);
  send("/v1/identify", { profile: profileFor(profile) });
}

export function track(event: string, properties?: Props, value?: number) {
  if (!event) return;
  const payload: Props = { event, properties: properties || {}, profile: profileFor() };
  if (typeof value === "number") payload.value = value;
  send("/v1/track", payload);
}

/** Forget the stored identity (e.g. on logout). The cookie id stays for anonymous analytics. */
export function reset() {
  try {
    storage("localStorage")?.removeItem(IDENTITY_KEY);
  } catch {
    /* ignore */
  }
}

function activeOnSite() {
  const s = storage("sessionStorage");
  const last = Number(s?.getItem(SESSION_KEY) || 0);
  if (Date.now() - last < SESSION_MS) return;
  s?.setItem(SESSION_KEY, String(Date.now()));
  track("Active on Site", { url: location.href, referrer: document.referrer || undefined });
}

type ShopifyVariant = { id?: number; name?: string; price?: number };
type ShopifyMeta = { page?: { pageType?: string }; product?: { id?: number; vendor?: string; type?: string; variants?: ShopifyVariant[] } };

/**
 * On Shopify storefronts: Viewed Product from the page's product data, and the anonymous
 * id as a cart attribute (once per session) so the order webhook links to this browsing.
 */
function shopifyAuto() {
  const w = window as Window & { Shopify?: { shop?: string }; ShopifyAnalytics?: { meta?: ShopifyMeta } };
  if (!w.Shopify?.shop) return;
  const meta = w.ShopifyAnalytics?.meta;
  const product = meta?.product;
  if (product && meta?.page?.pageType === "product") {
    const variant = product.variants?.[0];
    const name = variant?.name && (product.variants?.length ?? 0) > 1 ? variant.name.replace(/ - [^-]+$/, "") : variant?.name;
    const image = document.querySelector<HTMLMetaElement>('meta[property="og:image"]')?.content;
    track("Viewed Product", {
      product_id: product.id !== undefined ? String(product.id) : undefined,
      name: name || document.title,
      price: typeof variant?.price === "number" ? variant.price / 100 : undefined,
      url: location.origin + location.pathname,
      image_url: image && image.startsWith("http") ? image : undefined,
      vendor: product.vendor || undefined,
      categories: product.type ? [product.type] : undefined,
    });
  }
  const s = storage("sessionStorage");
  if (s?.getItem("cx_cart_linked")) return;
  fetch("/cart/update.js", {
    method: "POST",
    headers: { "Content-Type": "application/json" },
    body: JSON.stringify({ attributes: { _caltrixio_aid: anonymousId() } }),
  })
    .then((r) => r.ok && s?.setItem("cx_cart_linked", "1"))
    .catch(() => {});
}

export function init(c: Config) {
  if (!c?.key || !c.endpoint) return;
  config = c;
  // Honor Global Privacy Control (a CCPA opt-out signal): no cookie, no tracking.
  disabled = (navigator as Navigator & { globalPrivacyControl?: boolean }).globalPrivacyControl === true;
  identifyFromClick();
  if (!disabled) {
    activeOnSite();
    shopifyAuto();
  }
  // Signup forms collect consent, so they show even with GPC; they set no tracking cookie
  // until someone submits.
  const endpoint = c.endpoint.replace(/\/$/, "");
  const start = () => {
    loadForms({
      key: c.key,
      endpoint,
      anonymousId: () => (disabled ? "" : anonymousId()),
      remember: (email) => remember({ email }),
      known: () => {
        const k = knownIdentity();
        return Boolean(k.email || k.external_id || k.phone || k.linked);
      },
    });
    // Reviews are public content: they show with or without tracking consent.
    loadReviews({ key: c.key, endpoint });
  };
  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", start, { once: true });
  else start();
}

type Command = [string, ...unknown[]];

const api = { init, identify, track, reset, anonymousId };

declare global {
  interface Window {
    caltrixio?: typeof api;
    _cx?: Command[] | { push: (c: Command) => void };
  }
}

function run(cmd: Command) {
  const [name, ...args] = cmd;
  const fn = (api as Record<string, unknown>)[name];
  if (typeof fn === "function") (fn as (...a: unknown[]) => void)(...args);
}

(function boot() {
  if (window.caltrixio) return;
  window.caltrixio = api;
  const script = document.currentScript as HTMLScriptElement | null;
  if (script?.dataset.key && script.dataset.endpoint) {
    init({ key: script.dataset.key, endpoint: script.dataset.endpoint });
  }
  const queued = Array.isArray(window._cx) ? window._cx : [];
  window._cx = { push: run };
  queued.forEach(run);
})();
