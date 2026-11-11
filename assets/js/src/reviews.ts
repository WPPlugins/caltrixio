/**
 * Review widgets. Place on a product page:
 *   <div data-caltrixio-reviews="PRODUCT_ID"></div>  summary and reviews, 10 at a time
 *   <div data-caltrixio-stars="PRODUCT_ID"></div>    average stars and count
 * "store" instead of a product id shows reviews of every product. All text is set with
 * textContent: review content never becomes markup.
 *
 * Star badges on one page share one request. A product's reviews widget also adds
 * schema.org Product rating markup (JSON-LD) so search results can show the stars; turn it
 * off with data-caltrixio-schema="off" when the theme already outputs it.
 */

type Review = {
  id: string;
  product_name: string;
  author: string;
  rating: number;
  title: string;
  body: string;
  verified: boolean;
  reply?: string;
  created_at: string;
};
type Summary = { count: number; average: number; distribution: number[] };
type Feed = { summary: Summary; reviews: Review[]; has_more: boolean };
type Options = { key: string; endpoint: string };

const GOLD = "#E0A82E";
const MUTED = "#6B7785";

function el<K extends keyof HTMLElementTagNameMap>(tag: K, style: string, text?: string): HTMLElementTagNameMap[K] {
  const e = document.createElement(tag);
  e.setAttribute("style", style);
  if (text !== undefined) e.textContent = text;
  return e;
}

function stars(value: number, size = 16): HTMLSpanElement {
  const s = el("span", `color:${GOLD};font-size:${size}px;letter-spacing:1px;line-height:1`);
  const full = Math.round(value);
  s.textContent = "★".repeat(full) + "☆".repeat(5 - full);
  s.setAttribute("aria-label", `${value.toFixed(1)} out of 5 stars`);
  s.setAttribute("role", "img");
  return s;
}

const dateFmt = (iso: string) => {
  try {
    return new Date(iso).toLocaleDateString(undefined, { year: "numeric", month: "short", day: "numeric" });
  } catch {
    return "";
  }
};

async function fetchFeed(o: Options, product: string, page: number): Promise<Feed | null> {
  const q = new URLSearchParams({ key: o.key, page: String(page) });
  if (product !== "store") q.set("product_id", product);
  try {
    const res = await fetch(`${o.endpoint}/v1/reviews?${q}`);
    return res.ok ? ((await res.json()) as Feed) : null;
  } catch {
    return null;
  }
}

// The server takes up to 50 products a request.
const BATCH = 50;

async function fetchSummaries(o: Options, products: string[]): Promise<Record<string, Summary>> {
  const out: Record<string, Summary> = {};
  for (let i = 0; i < products.length; i += BATCH) {
    const q = new URLSearchParams({ key: o.key, product_id: products.slice(i, i + BATCH).join(",") });
    try {
      const res = await fetch(`${o.endpoint}/v1/reviews/summary?${q}`);
      if (res.ok) Object.assign(out, ((await res.json()) as { summaries: Record<string, Summary> }).summaries);
    } catch {
      /* stars stay empty */
    }
  }
  return out;
}

function renderStars(node: HTMLElement, summary: Summary | undefined) {
  node.textContent = "";
  if (!summary?.count) return;
  const wrap = el("span", "display:inline-flex;align-items:center;gap:6px;font-size:14px");
  wrap.append(stars(summary.average), el("span", `color:${MUTED}`, `${summary.average.toFixed(1)} (${summary.count})`));
  node.append(wrap);
}

// schema.org markup for a product's rating, from the same feed the widget shows.
function addSchema(node: HTMLElement, product: string, feed: Feed) {
  if (product === "store" || !feed.summary.count || node.dataset.caltrixioSchema === "off") return;
  const name = feed.reviews[0]?.product_name || document.title;
  const data = {
    "@context": "https://schema.org",
    "@type": "Product",
    name,
    aggregateRating: { "@type": "AggregateRating", ratingValue: feed.summary.average, reviewCount: feed.summary.count, bestRating: 5, worstRating: 1 },
    review: feed.reviews.slice(0, 5).map((r) => ({
      "@type": "Review",
      author: { "@type": "Person", name: r.author },
      datePublished: r.created_at.slice(0, 10),
      reviewRating: { "@type": "Rating", ratingValue: r.rating, bestRating: 5, worstRating: 1 },
      ...(r.title ? { name: r.title } : {}),
      reviewBody: r.body,
    })),
  };
  const script = document.createElement("script");
  script.type = "application/ld+json";
  // A review can't close the script tag: "<" is escaped inside JSON strings.
  script.textContent = JSON.stringify(data).replace(/</g, "\\u003c");
  node.append(script);
}

function reviewItem(r: Review, showProduct: boolean): HTMLElement {
  const item = el("article", "padding:16px 0;border-top:1px solid #E6ECF1");
  const head = el("div", "display:flex;flex-wrap:wrap;align-items:center;gap:8px");
  head.append(stars(r.rating, 15));
  if (r.title) head.append(el("strong", "font-size:15px", r.title));
  item.append(head);
  item.append(el("p", "margin:6px 0 0;white-space:pre-line;font-size:15px;line-height:1.55", r.body));
  const meta = [r.author, r.verified ? "Verified buyer" : "", showProduct ? r.product_name : "", dateFmt(r.created_at)].filter(Boolean).join(" · ");
  item.append(el("p", `margin:6px 0 0;font-size:13px;color:${MUTED}`, meta));
  if (r.reply) {
    const reply = el("div", "margin-top:10px;padding:8px 12px;border-left:2px solid #C9D3DC;background:#F6F8FA;font-size:14px");
    reply.append(el("strong", "display:block;font-size:12px;color:#4F5F70", "Reply from the store"), el("span", "white-space:pre-line", r.reply));
    item.append(reply);
  }
  return item;
}

async function renderReviews(node: HTMLElement, o: Options, product: string, first: Feed) {
  node.textContent = "";
  const box = el("section", "font-family:inherit;color:inherit;max-width:760px");
  box.setAttribute("aria-label", "Customer reviews");
  const top = el("div", "display:flex;flex-wrap:wrap;align-items:center;gap:12px;margin-bottom:8px");
  top.append(el("h3", "margin:0;font-size:20px", "Customer reviews"));
  if (first.summary.count) {
    const sum = el("span", "display:inline-flex;align-items:center;gap:8px");
    sum.append(stars(first.summary.average, 18), el("span", `color:${MUTED};font-size:14px`, `${first.summary.average.toFixed(1)} out of 5, ${first.summary.count} review${first.summary.count === 1 ? "" : "s"}`));
    top.append(sum);
  }
  box.append(top);
  if (!first.summary.count) {
    box.append(el("p", `margin:0;color:${MUTED};font-size:14px`, "No reviews yet."));
    node.append(box);
    return;
  }
  const list = el("div", "");
  first.reviews.forEach((r) => list.append(reviewItem(r, product === "store")));
  box.append(list);
  let page = 0;
  if (first.has_more) {
    const more = el("button", "margin-top:12px;padding:8px 16px;border:1px solid #C9D3DC;border-radius:6px;background:#fff;cursor:pointer;font:inherit;font-size:14px", "Show more reviews");
    more.type = "button";
    more.addEventListener("click", async () => {
      more.disabled = true;
      page++;
      const next = await fetchFeed(o, product, page);
      more.disabled = false;
      if (!next) return;
      next.reviews.forEach((r) => list.append(reviewItem(r, product === "store")));
      if (!next.has_more) more.remove();
    });
    box.append(more);
  }
  node.append(box);
  addSchema(node, product, first);
}

// Product ids longer than this are not product ids (the server refuses them).
const MAX_PRODUCT_ID = 100;

const productOf = (v: string | undefined) => {
  const id = (v ?? "").trim();
  return id && id.length <= MAX_PRODUCT_ID ? id : "";
};

export function loadReviews(o: Options) {
  const widgets = Array.from(document.querySelectorAll<HTMLElement>("[data-caltrixio-reviews]"));
  const badges = Array.from(document.querySelectorAll<HTMLElement>("[data-caltrixio-stars]")).filter((n) => n.dataset.caltrixioReviews === undefined);

  const feeds = new Map<string, Promise<Feed | null>>();
  for (const node of widgets) {
    const product = productOf(node.dataset.caltrixioReviews);
    if (!product) continue;
    if (!feeds.has(product)) feeds.set(product, fetchFeed(o, product, 0));
    feeds.get(product)!.then((feed) => feed && renderReviews(node, o, product, feed));
  }

  // Store-wide stars come from the store feed; product stars from one batched request.
  const store = badges.filter((n) => productOf(n.dataset.caltrixioStars) === "store");
  if (store.length) {
    if (!feeds.has("store")) feeds.set("store", fetchFeed(o, "store", 0));
    feeds.get("store")!.then((feed) => feed && store.forEach((n) => renderStars(n, feed.summary)));
  }
  const products = badges.filter((n) => !["", "store"].includes(productOf(n.dataset.caltrixioStars)));
  if (products.length) {
    const ids = Array.from(new Set(products.map((n) => productOf(n.dataset.caltrixioStars))));
    fetchSummaries(o, ids).then((sums) => products.forEach((n) => renderStars(n, sums[productOf(n.dataset.caltrixioStars)])));
  }
}
