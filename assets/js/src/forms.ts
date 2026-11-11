/**
 * Signup forms served by Caltrixio: popup, flyout, full page and embedded. Rendered in a
 * Shadow DOM so store themes cannot break them, and built with textContent only: form
 * copy written in the dashboard can never inject markup into the store.
 *
 * Embedded forms render into <div data-caltrixio-form="FORM_ID"></div>.
 *
 * previewForm draws the same form, step by step, inside a box: the dashboard's form
 * builder shows it, so the preview is exactly what the store shows.
 */

export type FormContent = {
  title: string;
  body: string;
  image_url: string;
  button_label: string;
  ask_first_name: boolean;
  ask_last_name?: boolean;
  ask_phone?: boolean;
  consent_text: string;
  success_title: string;
  success_body: string;
  coupon_code?: string;
  success_button?: string;
  success_url?: string;
  image_position?: "top" | "left" | "";
  position?: "bottom_right" | "bottom_left" | "";
  teaser_text?: string;
  intro_title?: string;
  intro_body?: string;
  intro_yes?: string;
  intro_no?: string;
  details_title?: string;
  details_body?: string;
  details_button?: string;
  details_phone?: boolean;
  details_birthday?: boolean;
  details_question?: string;
  details_options?: string[];
  wheel?: { label: string }[];
  background: string;
  text_color: string;
  button_color: string;
  button_text: string;
};

type FormRules = {
  delay_seconds: number;
  scroll_percent: number;
  exit_intent: boolean;
  hide_days: number;
  show_on_mobile: boolean;
  hide_on_desktop?: boolean;
  exclude_paths: string[];
  include_paths?: string[];
  hide_from_known?: boolean;
};

export type Kind = "popup" | "flyout" | "full_page" | "embed";
export type PublicForm = { id: string; kind: Kind; content: FormContent; rules: FormRules; variant_b?: FormContent; ab_percent?: number; variant?: "a" | "b" };

type Env = { key: string; endpoint: string; anonymousId: () => string; remember: (email: string) => void; known: () => boolean };

const SUBSCRIBED_KEY = "cx_subscribed";
const hex = /^#[0-9a-fA-F]{6}$/;
const PHONE_WIDTH = "(max-width: 640px)";

/** The server's phone rule (profile fields): a leading +, then 8 to 15 digits; spaces,
 * dashes, dots and parentheses allowed between them. */
function validPhone(raw: string): boolean {
  if (!/^\+[\d\s().-]+$/.test(raw)) return false;
  const digits = raw.replace(/\D/g, "").length;
  return digits >= 8 && digits <= 15;
}

const viewed = new Set<string>();

function store(): Storage | null {
  try {
    return window.localStorage;
  } catch {
    return null;
  }
}

function save(key: string, value: string) {
  try {
    store()?.setItem(key, value);
  } catch {
    /* storage blocked */
  }
}

function pathMatches(patterns: string[] | undefined): boolean {
  const path = location.pathname;
  return (patterns || []).some((p) => {
    const re = new RegExp("^" + p.split("*").map((s) => s.replace(/[.*+?^${}()|[\]\\]/g, "\\$&")).join(".*") + "(/|$)");
    return re.test(path);
  });
}

function hiddenFor(key: string, days: number): boolean {
  const at = Number(store()?.getItem(key) || 0);
  return at > 0 && Date.now() - at < days * 86400000;
}

// The element the shadow root hangs on. It has no children of its own, so themes that hide
// empty divs (Shopify's Dawn: div:empty{display:none}) would hide the form with it.
function shadowHost(name: string): HTMLDivElement {
  const host = el("div", { "data-caltrixio": name });
  host.style.setProperty("display", "block", "important");
  return host;
}

function el<K extends keyof HTMLElementTagNameMap>(tag: K, attrs: Record<string, string> = {}, text?: string): HTMLElementTagNameMap[K] {
  const node = document.createElement(tag);
  for (const [k, v] of Object.entries(attrs)) node.setAttribute(k, v);
  if (text) node.textContent = text;
  return node;
}

// Phone layout: bottom sheets, single column. On the storefront it follows the screen
// width; a preview can ask for it.
const phoneRules = `.backdrop{align-items:flex-end;padding:0}.backdrop .card{border-radius:14px 14px 0 0;max-height:85vh;overflow:auto}.corner{bottom:0;left:0;right:0;width:100%;max-width:none}.corner .card{border-radius:14px 14px 0 0}.split{display:block}.split img.hero{max-height:180px}.inner{padding:24px 20px}.page .inner{padding:24px 4px}h2{font-size:22px}`;

function css(c: FormContent, kind: Kind, phone = false): string {
  const color = (v: string, d: string) => (hex.test(v) ? v : d);
  const bg = color(c.background, "#FFFFFF");
  const fg = color(c.text_color, "#0D1B2B");
  const btn = color(c.button_color, "#03624C");
  const btnText = color(c.button_text, "#FFFFFF");
  const side = c.position === "bottom_left" ? "left" : "right";
  const split = c.image_position === "left" && (kind === "popup" || kind === "full_page");
  const width = { popup: split ? "760px" : "440px", flyout: "360px", full_page: split ? "960px" : "520px", embed: "560px" }[kind];
  return `
:host{all:initial}
*{box-sizing:border-box;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Helvetica,Arial,sans-serif}
.backdrop{position:fixed;inset:0;background:rgba(13,27,43,.45);display:flex;align-items:center;justify-content:center;z-index:2147483646;padding:16px;animation:fade .2s ease-out}
.page{position:fixed;inset:0;background:${bg};display:flex;align-items:center;justify-content:center;z-index:2147483646;padding:24px;overflow:auto;animation:fade .2s ease-out}
.corner{position:fixed;bottom:20px;${side}:20px;z-index:2147483646;width:calc(100% - 40px);max-width:${width};animation:rise .25s ease-out}
.card{position:relative;width:100%;max-width:${width};background:${bg};color:${fg};border-radius:12px;overflow:hidden}
.popup .card,.corner .card{box-shadow:0 24px 60px rgba(13,27,43,.25)}
.backdrop .card{animation:rise .25s ease-out}
.embed{border:1px solid rgba(13,27,43,.12)}
.split{display:grid;grid-template-columns:1fr 1fr}
.split img.hero{height:100%;max-height:none;margin:0;border-radius:0}
.inner{padding:${kind === "flyout" ? "22px" : "28px"}}
img.hero{display:block;width:100%;max-height:200px;object-fit:cover;border-radius:8px;margin-bottom:18px}
.page .inner{padding:40px}
h2{margin:0 0 8px;font-size:${kind === "full_page" ? "30px" : kind === "flyout" ? "19px" : "22px"};line-height:1.25;letter-spacing:-.01em}
p{margin:0 0 16px;font-size:15px;line-height:1.55;opacity:.85}
form{display:flex;flex-direction:column;gap:10px}
.row{display:flex;gap:10px}.row input{min-width:0}
input{width:100%;height:46px;padding:0 14px;border:1px solid rgba(13,27,43,.25);border-radius:8px;font-size:16px;color:#0D1B2B;background:#fff}
input:focus{outline:2px solid ${btn};outline-offset:1px}
button.submit,a.submit{display:flex;align-items:center;justify-content:center;height:46px;border:0;border-radius:8px;background:${btn};color:${btnText};font-size:16px;font-weight:600;cursor:pointer;text-decoration:none;width:100%}
button.submit[disabled]{opacity:.6;cursor:default}
.consent{margin:4px 0 0;font-size:12px;line-height:1.5;opacity:.7}
.error{margin:0;font-size:13px;color:#B42318}
.coupon{display:flex;align-items:center;gap:8px;margin:0 0 16px;padding:10px 12px;border:2px dashed ${btn};border-radius:8px}
.coupon code{flex:1;font:600 18px/1.2 ui-monospace,SFMono-Regular,Menlo,monospace;letter-spacing:.06em;color:${fg}}
.coupon button{height:34px;padding:0 12px;border:0;border-radius:6px;background:${btn};color:${btnText};font-weight:600;cursor:pointer}
.close{position:absolute;top:8px;right:8px;z-index:1;width:36px;height:36px;border:0;border-radius:50%;background:transparent;color:${fg};font-size:22px;line-height:1;cursor:pointer;opacity:.7}
.close:hover{opacity:1;background:rgba(13,27,43,.06)}
.hp{position:absolute;left:-10000px;width:1px;height:1px;overflow:hidden}
.no{display:block;width:100%;margin-top:10px;border:0;background:none;color:${fg};font-size:14px;text-decoration:underline;opacity:.7;cursor:pointer}
.wheel{display:block;width:230px;max-width:100%;margin:0 auto 16px}
.wheel g.spin{transform-origin:120px 120px;transition:transform 3.6s cubic-bezier(.17,.67,.21,1)}
.inner>.submit{margin-top:12px}
.wheel path.slice{transition:opacity .4s ease-out}.wheel.landed path.slice{opacity:.3}.wheel.landed path.slice.won{opacity:1}
.wheel.ready{cursor:pointer}.wheel.ready .hub{transition:transform .2s ease-out;transform-origin:120px 120px}.wheel.ready:hover .hub{transform:scale(1.08)}
.wheel:focus-visible{outline:2px solid ${btn};outline-offset:4px;border-radius:50%}
select{width:100%;height:46px;padding:0 10px;border:1px solid rgba(13,27,43,.25);border-radius:8px;font-size:16px;color:#0D1B2B;background:#fff}
label.field{display:flex;flex-direction:column;gap:4px;font-size:13px;opacity:.85}
.prize{margin:0 0 12px;font-size:17px;font-weight:600}
.teaser{position:fixed;bottom:20px;${side}:20px;z-index:2147483645;display:flex;align-items:center;border-radius:999px;background:${btn};color:${btnText};box-shadow:0 8px 24px rgba(13,27,43,.25);animation:rise .25s ease-out}
.teaser button{border:0;background:transparent;color:inherit;font-size:15px;font-weight:600;cursor:pointer}
.teaser .open{height:44px;padding:0 6px 0 18px}.teaser .x{width:36px;height:44px;font-size:18px;opacity:.8}
@keyframes fade{from{opacity:0}}@keyframes rise{from{opacity:0;transform:translateY(12px)}}
@media ${PHONE_WIDTH}{${phoneRules}}${phone ? phoneRules : ""}
@media (prefers-reduced-motion:reduce){.backdrop,.page,.card,.corner,.teaser{animation:none}}
`;
}

const SVG = "http://www.w3.org/2000/svg";

function svg<K extends keyof SVGElementTagNameMap>(tag: K, attrs: Record<string, string>, text?: string): SVGElementTagNameMap[K] {
  const node = document.createElementNS(SVG, tag);
  for (const [k, v] of Object.entries(attrs)) node.setAttribute(k, v);
  if (text) node.textContent = text;
  return node;
}

/** A spin-to-win wheel. spin(i) turns it so prize i stops under the pointer. */
function wheel(c: FormContent, prizes: { label: string }[]) {
  const btn = hex.test(c.button_color) ? c.button_color : "#03624C";
  const btnText = hex.test(c.button_text) ? c.button_text : "#FFFFFF";
  const fg = hex.test(c.text_color) ? c.text_color : "#0D1B2B";
  const n = prizes.length;
  const seg = 360 / n;
  const root = svg("svg", { class: "wheel", viewBox: "0 0 240 240", role: "img", "aria-label": "Prize wheel: " + prizes.map((p) => p.label).join(", ") });
  const g = svg("g", { class: "spin" });
  const point = (deg: number, r: number) => {
    const a = ((deg - 90) * Math.PI) / 180;
    return [120 + r * Math.cos(a), 120 + r * Math.sin(a)];
  };
  const slices: SVGPathElement[] = [];
  prizes.forEach((p, i) => {
    const [x1, y1] = point(i * seg, 112);
    const [x2, y2] = point((i + 1) * seg, 112);
    const dark = i % 2 === 0;
    const slice = svg("path", { class: "slice", d: `M120 120 L${x1} ${y1} A112 112 0 ${seg > 180 ? 1 : 0} 1 ${x2} ${y2} Z`, fill: dark ? btn : btn + "26", stroke: "#fff", "stroke-width": "2" });
    slices.push(slice);
    g.appendChild(slice);
    const mid = i * seg + seg / 2;
    const [tx, ty] = point(mid, 70);
    const t = svg("text", { x: String(tx), y: String(ty), fill: dark ? btnText : fg, "font-size": n > 6 ? "10" : "12", "font-weight": "600", "text-anchor": "middle", "dominant-baseline": "middle", transform: `rotate(${mid} ${tx} ${ty})` }, p.label.slice(0, 24));
    g.appendChild(t);
  });
  root.appendChild(g);
  const hub = svg("g", { class: "hub" });
  hub.appendChild(svg("circle", { cx: "120", cy: "120", r: "22", fill: "#fff", stroke: btn, "stroke-width": "3" }));
  hub.appendChild(svg("text", { x: "120", y: "121", fill: btn, "font-size": "10", "font-weight": "700", "letter-spacing": ".5", "text-anchor": "middle", "dominant-baseline": "middle" }, "SPIN"));
  root.appendChild(hub);
  root.appendChild(svg("path", { d: "M120 22 L110 2 L130 2 Z", fill: fg }));
  // Spins so prize i stops under the pointer, then lights it up. With reduced motion it
  // turns once, quickly, instead of five times.
  const spin = (i: number) =>
    new Promise<void>((done) => {
      const reduce = window.matchMedia("(prefers-reduced-motion: reduce)").matches;
      const turns = reduce ? 1 : 5;
      const seconds = reduce ? 1.2 : 3.6;
      g.style.transition = `transform ${seconds}s cubic-bezier(.17,.67,.21,1)`;
      // Apply the transition before the turn, or the browser jumps straight to the end.
      void g.getBoundingClientRect();
      g.style.transform = `rotate(${turns * 360 + (360 - (i * seg + seg / 2))}deg)`;
      setTimeout(() => {
        slices[i]?.classList.add("won");
        root.classList.add("landed");
        done();
      }, seconds * 1000 + 150);
    });
  return { root, spin };
}

/** Which step of a form to show, and how, in a preview. */
export type PreviewStep = "intro" | "form" | "details" | "success" | "teaser";
export type PreviewOptions = { step: PreviewStep; phone?: boolean; couponCode?: string; prize?: string };
type Preview = PreviewOptions & { box: HTMLElement };

function render(form: PublicForm, env: Env | null, mount: HTMLElement | null, preview?: Preview) {
  const { kind, content: c } = form;
  const overlay = kind !== "embed";
  const host = shadowHost("form");
  const root = host.attachShadow({ mode: "open" });
  root.appendChild(el("style", {}, css(c, kind, preview?.phone)));

  const split = c.image_position === "left" && (kind === "popup" || kind === "full_page") && c.image_url?.startsWith("https://");
  const card = el("div", { class: "card" + (kind === "embed" ? " embed" : "") + (split ? " split" : "") });
  const inner = el("div", { class: "inner" });
  const titleId = "cx-title-" + form.id;

  let restoreFocus: Element | null = null;
  const close = (remember = true) => {
    if (preview || !env) return;
    if (remember) save("cx_form_" + form.id, String(Date.now()));
    host.remove();
    document.removeEventListener("keydown", onKey);
    (restoreFocus as HTMLElement | null)?.focus?.();
    if (remember && !store()?.getItem(SUBSCRIBED_KEY)) showTeaser(form, env);
  };
  const onKey = (e: KeyboardEvent) => {
    if (e.key === "Escape") close();
  };

  if (overlay) {
    const x = el("button", { class: "close", type: "button", "aria-label": "Close" }, "×");
    x.addEventListener("click", () => close());
    card.appendChild(x);
  }
  if (c.image_url && c.image_url.startsWith("https://")) card.appendChild(el("img", { class: "hero", src: c.image_url, alt: "" }));
  card.appendChild(inner);
  const prizes = c.wheel && c.wheel.length >= 2 ? c.wheel : null;
  const spinner = prizes ? wheel(c, prizes) : null;
  // Before signing up, a click on the wheel moves the visitor on: past the opening
  // question, or into the email field. readyToSpin() takes over once they can spin.
  let onWheel: (() => void) | null = null;
  if (spinner) {
    spinner.root.style.cursor = "pointer";
    spinner.root.addEventListener("click", () => onWheel?.());
  }
  const showSignup = () => {
    onWheel = () => (first ?? emailInput).focus({ preventScroll: true });
    inner.replaceChildren();
    if (spinner) inner.appendChild(spinner.root);
    inner.appendChild(el("h2", { id: titleId }, c.title));
    if (c.body) inner.appendChild(el("p", {}, c.body));
    inner.appendChild(formEl);
  };

  const formEl = el("form", { novalidate: "" });
  const input = (name: string, type: string, placeholder: string, autocomplete: string) =>
    el("input", { type, name, autocomplete, placeholder, "aria-label": placeholder });
  const first = c.ask_first_name ? input("first_name", "text", "First name", "given-name") : null;
  const last = c.ask_last_name ? input("last_name", "text", "Last name", "family-name") : null;
  if (first && last) {
    const row = el("div", { class: "row" });
    row.append(first, last);
    formEl.appendChild(row);
  } else if (first || last) formEl.appendChild((first || last)!);
  const emailInput = input("email", "email", "Email address", "email");
  emailInput.required = true;
  formEl.appendChild(emailInput);
  const phoneInput = c.ask_phone ? input("phone", "tel", "Phone (optional), e.g. +1 312 555 0142", "tel") : null;
  if (phoneInput) formEl.appendChild(phoneInput);
  // Honeypot: invisible to people and screen readers, filled by bots.
  const hp = el("div", { class: "hp", "aria-hidden": "true" });
  hp.appendChild(el("input", { type: "text", name: "nickname", tabindex: "-1", autocomplete: "off" }));
  formEl.appendChild(hp);
  const error = el("p", { class: "error", role: "alert" });
  error.hidden = true;
  formEl.appendChild(error);
  const submit = el("button", { class: "submit", type: "submit" }, c.button_label);
  formEl.appendChild(submit);
  if (c.consent_text) formEl.appendChild(el("p", { class: "consent" }, c.consent_text));
  // An opening yes/no step comes first when the form has one.
  if (c.intro_title) {
    inner.appendChild(el("h2", { id: titleId }, c.intro_title));
    if (c.intro_body) inner.appendChild(el("p", {}, c.intro_body));
    if (spinner) inner.prepend(spinner.root);
    const yes = el("button", { class: "submit", type: "button" }, c.intro_yes || "Yes");
    const goOn = () => {
      showSignup();
      (first ?? emailInput).focus({ preventScroll: true });
    };
    yes.addEventListener("click", goOn);
    onWheel = goOn;
    inner.appendChild(yes);
    if (c.intro_no) {
      const no = el("button", { class: "no", type: "button" }, c.intro_no);
      no.addEventListener("click", () => close());
      inner.appendChild(no);
    }
  } else {
    showSignup();
  }

  const fail = (msg: string, focus?: HTMLInputElement | null) => {
    error.textContent = msg;
    error.hidden = false;
    focus?.focus();
  };

  formEl.addEventListener("submit", (e) => {
    e.preventDefault();
    if (preview || !env) return;
    const email = emailInput.value.trim();
    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) return fail("Enter a valid email address.", emailInput);
    const phone = phoneInput?.value.trim() || "";
    if (phone && !validPhone(phone)) return fail("Enter your phone number with the country code, like +1 312 555 0142.", phoneInput);
    submit.disabled = true;
    error.hidden = true;
    const body = JSON.stringify({
      key: env.key,
      email,
      first_name: first?.value.trim() || "",
      last_name: last?.value.trim() || "",
      phone,
      anonymous_id: env.anonymousId(),
      page_url: location.href,
      nickname: (hp.querySelector("input") as HTMLInputElement).value,
      variant: form.variant || "a",
    });
    fetch(env.endpoint + "/v1/forms/" + form.id + "/submit", { method: "POST", body, headers: { "Content-Type": "text/plain" } })
      .then(async (res) => {
        const data = await res.json().catch(() => ({}));
        if (!res.ok) throw new Error(data?.error?.fields?.email || data?.error?.fields?.phone || data?.error?.message || "Something went wrong. Please try again.");
        save(SUBSCRIBED_KEY, "1");
        env.remember(email);
        const confirm = data?.status === "confirm";
        const code = typeof data?.coupon_code === "string" ? data.coupon_code : "";
        const prize = data?.prize && typeof data.prize.index === "number" ? (data.prize as { index: number; label: string; reward?: boolean }) : null;
        const finish = () => success(confirm, code, prize && prize.reward !== false ? prize.label : "");
        const next = () => (typeof data?.details_token === "string" && c.details_title ? details(data.details_token, finish) : finish());
        if (spinner && prize) {
          readyToSpin(spinner, prize, next);
        } else {
          next();
        }
      })
      .catch((err: Error) => {
        fail(err.message);
        submit.disabled = false;
      });
  });

  /**
   * The prize is already chosen (the server picks it, the same one for the same email).
   * The visitor spins the wheel (the button or the wheel itself), sees the slice it stops
   * on, then goes on to claim it.
   */
  function readyToSpin(w: { root: SVGSVGElement; spin: (i: number) => Promise<void> }, prize: { index: number; label: string; reward?: boolean }, claim: () => void) {
    inner.replaceChildren(w.root);
    const heading = el("h2", { id: titleId }, "Spin the wheel to see what you won");
    inner.appendChild(heading);
    const btn = el("button", { class: "submit", type: "button" }, "Spin");
    inner.appendChild(btn);
    // Without the flag (an older API), a prize counts as a reward.
    const won = prize.reward !== false;
    const go = () =>
      w.spin(prize.index).then(() => {
        heading.textContent = won ? `You won ${prize.label}!` : "No prize this time";
        btn.textContent = won ? "Claim my prize" : "Continue";
        btn.disabled = false;
        btn.addEventListener("click", claim, { once: true });
        btn.focus({ preventScroll: true });
      });
    const wheelEl = w.root;
    const prizesLabel = wheelEl.getAttribute("aria-label") || "";
    wheelEl.classList.add("ready");
    wheelEl.setAttribute("tabindex", "0");
    wheelEl.setAttribute("role", "button");
    wheelEl.setAttribute("aria-label", "Spin the wheel");
    let spun = false;
    onWheel = null;
    const start = () => {
      if (spun) return;
      spun = true;
      btn.disabled = true;
      btn.textContent = "Spinning...";
      wheelEl.classList.remove("ready");
      wheelEl.removeAttribute("tabindex");
      wheelEl.setAttribute("role", "img");
      wheelEl.setAttribute("aria-label", prizesLabel); wheelEl.style.cursor = "";
      go();
    };
    btn.addEventListener("click", start, { once: true });
    wheelEl.addEventListener("click", start);
    wheelEl.addEventListener("keydown", (e) => {
      if (e.key === "Enter" || e.key === " ") {
        e.preventDefault();
        start();
      }
    });
    btn.focus({ preventScroll: true });
  }

  /** Second step: more about the subscriber, saved to their profile. Skippable. */
  function details(token: string, done: () => void) {
    inner.replaceChildren();
    inner.appendChild(el("h2", { id: titleId }, c.details_title || ""));
    if (c.details_body) inner.appendChild(el("p", {}, c.details_body));
    const step = el("form", { novalidate: "" });
    const phone = c.details_phone ? input("phone", "tel", "Phone, e.g. +1 312 555 0142", "tel") : null;
    if (phone) step.appendChild(phone);
    let birthday: HTMLInputElement | null = null;
    if (c.details_birthday) {
      const lab = el("label", { class: "field" }, "Birthday");
      birthday = el("input", { type: "date", name: "birthday", autocomplete: "bday" });
      lab.appendChild(birthday);
      step.appendChild(lab);
    }
    let answer: HTMLSelectElement | null = null;
    if (c.details_question && c.details_options?.length) {
      const lab = el("label", { class: "field" }, c.details_question);
      answer = el("select", { name: "answer" });
      answer.appendChild(el("option", { value: "" }, "Choose one"));
      for (const o of c.details_options) answer.appendChild(el("option", { value: o }, o));
      lab.appendChild(answer);
      step.appendChild(lab);
    }
    const err = el("p", { class: "error", role: "alert" });
    err.hidden = true;
    step.appendChild(err);
    const saveBtn = el("button", { class: "submit", type: "submit" }, c.details_button || "Save");
    step.appendChild(saveBtn);
    const skip = el("button", { class: "no", type: "button" }, "Skip");
    skip.addEventListener("click", done);
    step.appendChild(skip);
    step.addEventListener("submit", (e) => {
      e.preventDefault();
      if (preview || !env) return;
      const ph = phone?.value.trim() || "";
      if (ph && !validPhone(ph)) {
        err.textContent = "Enter your phone number with the country code, like +1 312 555 0142.";
        err.hidden = false;
        return;
      }
      saveBtn.disabled = true;
      fetch(env.endpoint + "/v1/forms/" + form.id + "/details", {
        method: "POST",
        headers: { "Content-Type": "text/plain" },
        body: JSON.stringify({ key: env.key, token, phone: ph, birthday: birthday?.value || "", answer: answer?.value || "" }),
      })
        .then(async (res) => {
          if (!res.ok) {
            const data = await res.json().catch(() => ({}));
            throw new Error(data?.error?.message || "Something went wrong. Please try again.");
          }
          done();
        })
        .catch((e: Error) => {
          err.textContent = e.message;
          err.hidden = false;
          saveBtn.disabled = false;
        });
    });
    inner.appendChild(step);
    (phone ?? birthday ?? answer)?.focus({ preventScroll: true });
  }

  function success(confirm: boolean, uniqueCode: string, prize = "") {
    inner.replaceChildren();
    inner.appendChild(el("h2", { id: titleId }, confirm ? "Check your inbox" : c.success_title));
    if (prize && !confirm) inner.appendChild(el("p", { class: "prize" }, "You won: " + prize));
    inner.appendChild(el("p", {}, confirm ? "We sent you an email. Tap the link inside to confirm your subscription." : c.success_body));
    // A coupon is only shown once the subscription is complete: the subscriber's own
    // unique code from the server, or the form's shared code.
    const code = uniqueCode || c.coupon_code || "";
    if (!confirm && code) {
      const box = el("div", { class: "coupon" });
      box.appendChild(el("code", {}, code));
      const copy = el("button", { type: "button" }, "Copy");
      copy.addEventListener("click", () => {
        navigator.clipboard?.writeText(code).then(() => (copy.textContent = "Copied"), () => {});
      });
      box.appendChild(copy);
      inner.appendChild(box);
    }
    if (c.success_button) {
      const url = c.success_url || "";
      if (url.startsWith("https://") || url.startsWith("/")) {
        inner.appendChild(el("a", { class: "submit", href: url }, c.success_button));
      } else if (overlay) {
        const done = el("button", { class: "submit", type: "button" }, c.success_button);
        done.addEventListener("click", () => close(false));
        inner.appendChild(done);
      }
    }
  }

  if (preview) {
    // The step asked for, drawn in the preview box: no requests, no focus, no listeners.
    if (preview.step === "form") showSignup();
    else if (preview.step === "details" && c.details_title) details("", () => {});
    else if (preview.step === "success") success(false, preview.couponCode || "", preview.prize || "");
    if (overlay) {
      const wrap = el("div", { class: kind === "flyout" ? "corner" : kind === "full_page" ? "page" : "backdrop popup" });
      wrap.appendChild(card);
      root.appendChild(wrap);
    } else {
      root.appendChild(card);
    }
    preview.box.replaceChildren(host);
    return;
  }
  if (!env) return;

  if (overlay) {
    const wrap = el("div", kind === "flyout" ? { class: "corner", role: "dialog", "aria-labelledby": titleId } : { class: kind === "full_page" ? "page" : "backdrop popup", role: "dialog", "aria-modal": "true", "aria-labelledby": titleId });
    if (kind === "popup") {
      wrap.addEventListener("click", (e) => {
        if (e.target === wrap) close();
      });
    }
    wrap.appendChild(card);
    root.appendChild(wrap);
    restoreFocus = document.activeElement;
    document.body.appendChild(host);
    document.addEventListener("keydown", onKey);
    // A flyout sits in the corner: don't pull focus away from what the visitor is doing.
    if (kind !== "flyout") (c.intro_title ? (inner.querySelector("button.submit") as HTMLElement | null) : (first ?? emailInput))?.focus({ preventScroll: true });
  } else {
    root.appendChild(card);
    mount?.replaceChildren(host);
  }
  // One view per form and page load: reopening it from the teaser isn't a new view.
  if (viewed.has(form.id)) return;
  viewed.add(form.id);
  fetch(env.endpoint + "/v1/forms/" + form.id + "/view", { method: "POST", body: JSON.stringify({ key: env.key, variant: form.variant || "a" }), headers: { "Content-Type": "text/plain" }, keepalive: true }).catch(() => {});
}

/** The small tab that reopens a closed popup or flyout. */
function teaser(form: PublicForm, onOpen: () => void, onDismiss: () => void, phone = false): HTMLElement {
  const host = shadowHost("teaser");
  const root = host.attachShadow({ mode: "open" });
  root.appendChild(el("style", {}, css(form.content, form.kind, phone)));
  const tab = el("div", { class: "teaser" });
  const open = el("button", { class: "open", type: "button" }, form.content.teaser_text || "");
  open.addEventListener("click", onOpen);
  const x = el("button", { class: "x", type: "button", "aria-label": "Dismiss" }, "×");
  x.addEventListener("click", onDismiss);
  tab.append(open, x);
  root.appendChild(tab);
  return host;
}

function showTeaser(form: PublicForm, env: Env) {
  const c = form.content;
  if (!c.teaser_text || form.kind === "embed" || form.kind === "full_page" || hiddenFor("cx_teaser_" + form.id, form.rules.hide_days)) return;
  const host: HTMLElement = teaser(
    form,
    () => {
      host.remove();
      render(form, env, null);
    },
    () => {
      save("cx_teaser_" + form.id, String(Date.now()));
      host.remove();
    },
  );
  document.body.appendChild(host);
}

/**
 * Draws a form's step inside box, as the storefront shows it. Fixed-position parts (the
 * backdrop, the corner flyout, the teaser) are placed within box when it is a containing
 * block (e.g. transform: translateZ(0)). Returns a function that removes it.
 */
export function previewForm(box: HTMLElement, form: Pick<PublicForm, "id" | "kind" | "content">, opts: PreviewOptions): () => void {
  const full: PublicForm = { ...form, rules: { delay_seconds: 0, scroll_percent: 0, exit_intent: false, hide_days: 0, show_on_mobile: true, exclude_paths: [] } };
  if (opts.step === "teaser") {
    box.replaceChildren(teaser(full, () => {}, () => {}, opts.phone));
  } else {
    render(full, null, null, { ...opts, box });
  }
  return () => box.replaceChildren();
}

function schedule(form: PublicForm, env: Env) {
  const r = form.rules;
  if (store()?.getItem(SUBSCRIBED_KEY)) return;
  if (pathMatches(r.exclude_paths)) return;
  if (r.include_paths?.length && !pathMatches(r.include_paths)) return;
  if (r.hide_from_known && env.known()) return;
  const phone = window.matchMedia(PHONE_WIDTH).matches;
  if ((phone && !r.show_on_mobile) || (!phone && r.hide_on_desktop)) return;
  if (hiddenFor("cx_form_" + form.id, r.hide_days)) {
    showTeaser(form, env);
    return;
  }
  let shown = false;
  const show = () => {
    if (shown || document.querySelector('[data-caltrixio="form"]')) return;
    shown = true;
    window.removeEventListener("scroll", onScroll);
    document.removeEventListener("mouseout", onExit);
    render(form, env, null);
  };
  const onScroll = () => {
    const max = document.documentElement.scrollHeight - window.innerHeight;
    if (max > 0 && (window.scrollY / max) * 100 >= r.scroll_percent) show();
  };
  const onExit = (e: MouseEvent) => {
    if (!e.relatedTarget && e.clientY <= 0) show();
  };
  if (r.scroll_percent > 0) window.addEventListener("scroll", onScroll, { passive: true });
  if (r.exit_intent) document.addEventListener("mouseout", onExit);
  if (r.delay_seconds > 0 || (!r.scroll_percent && !r.exit_intent)) setTimeout(show, r.delay_seconds * 1000);
}

/** A/B test: each visitor keeps the variant they first got. */
function chooseVariant(form: PublicForm): PublicForm {
  if (!form.variant_b || !form.ab_percent) return form;
  const key = "cx_ab_" + form.id;
  let v = store()?.getItem(key);
  if (v !== "a" && v !== "b") {
    v = Math.random() * 100 < form.ab_percent ? "b" : "a";
    save(key, v);
  }
  return v === "b" ? { ...form, content: form.variant_b, variant: "b" } : { ...form, variant: "a" };
}

export function loadForms(env: Env) {
  if (typeof fetch !== "function") return;
  fetch(env.endpoint + "/v1/forms?key=" + encodeURIComponent(env.key))
    .then((r) => (r.ok ? r.json() : { forms: [] }))
    .then((data: { forms: PublicForm[] }) => {
      for (const raw of data.forms || []) {
        const form = chooseVariant(raw);
        if (form.kind === "embed") {
          document.querySelectorAll<HTMLElement>(`[data-caltrixio-form="${CSS.escape(form.id)}"]`).forEach((m) => render(form, env, m));
        } else {
          schedule(form, env);
        }
      }
    })
    .catch(() => {});
}
