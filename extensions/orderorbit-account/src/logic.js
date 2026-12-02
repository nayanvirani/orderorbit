/*
 * Pure helpers for the Growvia account blocks (no Shopify APIs, so they can be tested in
 * Node): which block to show, reward tiers, purchased products, reorder links and box styles.
 */

/** The page a target renders on: 'orders', 'profile' or 'order'. */
export function pageFor(target) {
  if (String(target).indexOf('order-status') !== -1) return 'order';
  if (String(target).indexOf('profile') !== -1) return 'profile';
  return 'orders';
}

/** The highest-priority published block for this placement. */
export function choose(payload, settings, ctx) {
  const list = (payload && payload.experiences) || [];
  const pinned = String((settings && settings.experience_id) || '').trim();
  const type = String((settings && settings.block) || '').trim();
  const now = ctx.now || Date.now();
  return list
    .filter((e) => (pinned ? e.id === pinned : e.type === type))
    .filter((e) => {
      if (e.starts_at && Date.parse(e.starts_at) > now) return false;
      if (e.ends_at && Date.parse(e.ends_at) <= now) return false;
      const codes = String((e.targeting && e.targeting.countries) || '').toUpperCase().split(',').map((s) => s.trim()).filter(Boolean);
      return !codes.length || codes.indexOf(String(ctx.country || '').toUpperCase()) !== -1;
    })
    .sort((a, b) => (b.priority || 0) - (a.priority || 0))[0] || null;
}

/**
 * A running A/B test (G39): each signed-in customer gets one version (a stable share of the test id
 * and their id), with its content and design. Null when their version hides the block.
 */
export function pickVersion(x, who) {
  let h = 2166136261;
  const text = x.id + ':' + who;
  for (let i = 0; i < text.length; i++) { h ^= text.charCodeAt(i); h = Math.imul(h, 16777619); }
  const bucket = (h >>> 0) % 100;
  let sum = 0;
  return x.variants.find((variant) => { sum += variant.alloc; return bucket < sum; }) || x.variants[0];
}

export function applyTest(exp, v) {
  if (v.hidden) return null;
  return Object.assign({}, exp, {
    template: v.template || exp.template,
    content: Object.assign({}, exp.content, v.content || {}),
    design: Object.assign({}, exp.design, v.design || {}),
    xv: v.key,
  });
}

/** "gid://shopify/ProductVariant/123" → "123". */
export function numericId(gid) {
  const m = String(gid || '').match(/(\d+)$/);
  return m ? m[1] : '';
}

/** Replaces {name} placeholders. */
export function fill(template, vars) {
  return String(template || '').replace(/\{(\w+)\}/g, (m, key) => (key in vars ? String(vars[key]) : m));
}

/** A cart permalink that adds these lines: https://shop/cart/123:1,456:2 */
export function cartLink(shopUrl, lines) {
  const parts = (lines || [])
    .filter((l) => numericId(l.variantId) && (l.quantity || 0) > 0)
    .map((l) => numericId(l.variantId) + ':' + l.quantity);
  return parts.length ? String(shopUrl || '').replace(/\/$/, '') + '/cart/' + parts.join(',') : null;
}

/** A store path (/pages/contact) or https link, made absolute; anything else is dropped. */
export function link(shopUrl, value) {
  const v = String(value || '').trim();
  if (/^https:\/\//i.test(v)) return v;
  if (v.charAt(0) === '/') return String(shopUrl || '').replace(/\/$/, '') + v;
  return null;
}

/** Orders that count (not cancelled). */
export function activeOrders(orders) {
  return (orders || []).filter((o) => !o.cancelledAt);
}

/** Total spend across the given orders. */
export function totalSpent(orders) {
  return Math.round(activeOrders(orders).reduce((n, o) => n + Number((o.totalPrice && o.totalPrice.amount) || 0), 0) * 100) / 100;
}

/**
 * The customer's reward tier from total spend.
 * @returns {{ tier, next, remaining, percent }}
 */
export function rewardTier(tiers, spent) {
  const sorted = (tiers || []).filter((t) => t && t.name).slice().sort((a, b) => Number(a.threshold || 0) - Number(b.threshold || 0));
  let tier = null;
  sorted.forEach((t) => { if (spent >= Number(t.threshold || 0)) tier = t; });
  const next = sorted.find((t) => spent < Number(t.threshold || 0)) || null;
  const from = tier ? Number(tier.threshold || 0) : 0;
  const to = next ? Number(next.threshold) : from;
  return {
    tier,
    next,
    remaining: next ? Math.round((to - spent) * 100) / 100 : 0,
    percent: next ? Math.max(0, Math.min(100, Math.round(((spent - from) / Math.max(1, to - from)) * 100))) : 100,
  };
}

/**
 * Products bought across orders, one entry per product with its latest variant.
 * @param sort 'recent' (latest purchase first) or 'frequent' (most bought first)
 */
export function purchasedProducts(orders, sort) {
  const map = {};
  let order = 0;
  activeOrders(orders).forEach((o) => {
    ((o.lineItems && o.lineItems.nodes) || []).forEach((l) => {
      const id = numericId(l.productId);
      if (!id) return;
      if (!map[id]) {
        map[id] = { productId: l.productId, variantId: l.variantId, title: l.title, image: l.image && l.image.url, count: 0, rank: order++ };
      }
      map[id].count += l.quantity || 1;
    });
  });
  const list = Object.keys(map).map((k) => map[k]);
  return sort === 'frequent' ? list.sort((a, b) => b.count - a.count || a.rank - b.rank) : list.sort((a, b) => a.rank - b.rank);
}

/** The step a shipment has reached: 0 ordered, 1 shipped, 2 out for delivery, 3 delivered. */
export function shipmentStep(order) {
  const fulfillments = (order && order.fulfillments && order.fulfillments.nodes) || [];
  let step = 0;
  fulfillments.forEach((f) => {
    const s = f.latestShipmentStatus;
    const n = s === 'DELIVERED' || s === 'PICKED_UP' ? 3 : s === 'OUT_FOR_DELIVERY' ? 2 : f.status === 'SUCCESS' || s ? 1 : 0;
    if (n > step) step = n;
  });
  return step;
}

/** A review link from the merchant's pattern. */
export function reviewLink(pattern, product, shopUrl) {
  const productUrl = product.url || (product.handle ? String(shopUrl || '').replace(/\/$/, '') + '/products/' + product.handle : String(shopUrl || ''));
  return link(shopUrl, fill(pattern || '{product_url}#reviews', { product_url: productUrl, handle: product.handle || '', product_id: numericId(product.productId) })) || productUrl;
}

const BANNER = ['banner'];
const PLAIN = ['compact', 'button'];
// Layouts drawn on a subdued box.
const SUBDUED = ['premium', 'slider', 'education', 'faq'];
const BORDERS = ['base', 'large', 'large-100', 'large-200'];

function size(kind, value) {
  const n = Math.round(Number(value) || 0);
  if (kind === 'px' && n > 0) return n + 'px';
  if (kind === 'percent' && n > 0) return Math.min(100, n) + '%';
  return undefined;
}

/** How a block's frame is drawn, from its layout and Design step (same rules as checkout blocks). */
export function boxStyle(style, design, as) {
  const d = design || {};
  const set = (key) => d[key] && d[key] !== 'auto';
  const custom = set('ck_background') || set('ck_border') || set('ck_radius') || set('ck_padding');
  const sized = {
    inlineSize: d.ck_width && d.ck_width !== 'full' ? size(d.ck_width, d.ck_width_value) : undefined,
    minBlockSize: d.ck_height === 'px' ? size('px', d.ck_height_value) : undefined,
  };
  // "Show as" in the Design step picks the frame. Shopify banners always add a status icon that can't be
  // hidden, so they are never used: banner-style layouts (and blocks saved as "Coloured banner") show as a tinted box.
  const legacyBanner = d.ck_frame === 'banner';
  const frame = d.ck_frame === 'box' || d.ck_frame === 'plain' || legacyBanner ? (legacyBanner ? 'box' : d.ck_frame) : null;
  if (frame === 'plain' || (!frame && !custom && (as === 'plain' || PLAIN.indexOf(style) !== -1))) return { kind: 'plain', props: {}, size: sized };
  const plain = !frame && (as === 'plain' || PLAIN.indexOf(style) !== -1);
  const border = set('ck_border') ? d.ck_border : plain ? 'none' : 'base';
  return {
    kind: 'box',
    props: {
      background: set('ck_background') ? d.ck_background : legacyBanner || as === 'subdued' || as === 'banner' || SUBDUED.indexOf(style) !== -1 || BANNER.indexOf(style) !== -1 ? 'subdued' : undefined,
      border: BORDERS.indexOf(border) !== -1 ? border + ' base ' + (d.ck_border_style || 'solid') : 'none',
      borderRadius: set('ck_radius') ? d.ck_radius : plain ? 'none' : 'base',
      padding: set('ck_padding') ? d.ck_padding : plain ? 'none' : 'base',
    },
    size: sized,
  };
}

/** Adds days to a date; with working days, Saturdays and Sundays don't count. */
export function addDays(date, n, business) {
  const d = new Date(date.getTime());
  let left = n;
  while (left > 0) {
    d.setUTCDate(d.getUTCDate() + 1);
    if (!business || (d.getUTCDay() % 6)) left -= 1;
  }
  return d;
}

const SHIPPED = ['IN_TRANSIT', 'OUT_FOR_DELIVERY', 'DELIVERED', 'ATTEMPTED_DELIVERY', 'CARRIER_PICKED_UP', 'PICKED_UP', 'READY_FOR_PICKUP'];

/**
 * Order progress: the merchant's steps laid out from the order's date (each step's days after the
 * one before), the current step for today, and how far along it is. A fulfilled, shipped or
 * delivered order has every step done. Null for cancelled orders or without steps.
 */
export function progressPlan(config, order, now) {
  if (!config || !order || order.cancelledAt || !(config.steps || []).length || !order.processedAt) return null;
  const business = config.counting === 'business';
  const start = new Date(order.processedAt);
  if (isNaN(start.getTime())) return null;
  const day = new Date(Date.UTC(start.getUTCFullYear(), start.getUTCMonth(), start.getUTCDate(), 12));
  let cursor = day;
  const steps = config.steps.map((s) => {
    const from = addDays(cursor, 1, business);
    const to = addDays(cursor, Math.max(1, Number(s.days) || 1), business);
    cursor = to;
    return { name: s.name, from, to };
  });
  const shipments = ((order.fulfillments && order.fulfillments.nodes) || []).map((f) => f.latestShipmentStatus);
  const shipped = order.fulfillmentStatus === 'FULFILLED' || shipments.some((s) => SHIPPED.indexOf(s) !== -1);
  const today = new Date(Date.UTC(now.getUTCFullYear(), now.getUTCMonth(), now.getUTCDate(), 12));
  let active = steps.findIndex((s) => today <= s.to);
  const late = !shipped && active === -1;
  if (active === -1) active = steps.length - 1;
  const last = steps[steps.length - 1];
  const pct = shipped ? 100 : Math.min(late ? 96 : 100, Math.max(3, Math.round(((today - day) / (last.to - day)) * 100)));
  const tracking = ((order.fulfillments && order.fulfillments.nodes) || []).map((f) => (f.trackingInformation || [])[0]).filter((t) => t && t.url)[0];
  return {
    start: day, shipBy: last.to, active, late, shipped, pct, tracking: tracking ? tracking.url : null,
    steps: steps.map((s, i) => Object.assign(s, { state: shipped || i < active ? 'done' : i === active ? 'now' : 'next' })),
  };
}
