// @ts-check

/**
 * OrderOrbit bundles. Items added from a bundle widget carry the line property
 * _oo_bundle = "<bundle id>|<offer index or m>|<group>", one group per "add to
 * cart" click; free gifts in the group also carry _oo_gift. When a group still
 * qualifies, its lines (gifts included) merge into one bundle line priced so the
 * shopper pays the offer price for the paid items and nothing for the gifts.
 * The bundle line uses the main product's own variant (the pack's first product,
 * or the first item picked); no extra product is created. Orders keep the
 * component lines, so Shopify deducts each product's inventory.
 *
 * Main product: mix and match, box and quantity tier bundles show as the product page's own product,
 * with the picked items inside it, so removing it removes them all. Priced by the bundle's pf:
 *   "items" (default): the picked items carry _oo_parent = the main product's variant id. It's only the
 *     line's name and photo, not an item: the line costs what the picked items cost after the rule.
 *   "main": the main product is added too (_oo_main = "1"), as it's what the line costs; the picked
 *     items are free. Shopify lists it among the line's items.
 * A group that doesn't meet its rule still merges under the main product, at full price for everything.
 *
 * Groups holding a subscription line (a selling plan) are left alone: Shopify doesn't allow
 * transforms on those lines, so the OrderOrbit discount prices them instead.
 *
 * Config (cart transform metafield $app:bundles), money in shop currency:
 *   { bundles: [{ id, title, image,
 *       o: [ null | { p: [productIds], t: "percentage"|"amount"|"fixed_price"|"none", v, n, gp, gq } ],
 *       mix: { p: [productIds] | c: [collectionIds], tiers: [[count, percent], ...],
 *              min, max, pp (limit per product), t: "fixed", v (box price), gp, gq, gm },
 *       q: [ null | { q (units), t, v, n, gp, gq } ]   one-product offers (quantity breaks, variant offers),
 *          merged only when the group holds more than one line (gifts, or units in different variants),
 *       mt: { p, r: "free"|"percent"|"fixed", t: [[count, value], ...] }   quantity tier groups ("<id>|t|<group>"),
 *       pf: "items"|"main",
 *       il: label of the line property that lists the bundle's items ("" = none) }] }
 * Build-your-own boxes only merge when they respect their size and limits. Gifts (gp = gift product
 * ids, gq = units, gm = items that unlock them) are free only within those; otherwise the gift lines
 * stay out of the bundle line and are paid at full price.
 *
 * @typedef {import("../generated/api").CartTransformRunInput} CartTransformRunInput
 * @typedef {import("../generated/api").CartTransformRunResult} CartTransformRunResult
 */

const numericId = (gid) => String(gid || '').split('/').pop();
const units = (lines) => lines.reduce((sum, line) => sum + line.qty, 0);
const total = (lines) => lines.reduce((sum, line) => sum + line.unit * line.qty, 0);

/**
 * Mix & match and build-your-own box: every item is one of the box's products (p) or in one of its
 * collections (c), and the box respects its size (min, max) and limit per product (pp).
 */
export function mixFits(mix, paid) {
  const allowed = (line) => (mix.c ? (line.collections || []).some((c) => mix.c.includes(c)) : (mix.p || []).includes(line.product));
  if (!paid.length || !paid.every(allowed)) return false;
  const count = units(paid);
  if ((mix.min && count < mix.min) || (mix.max && count > mix.max)) return false;
  if (mix.pp) {
    const per = {};
    for (const line of paid) {
      per[line.product] = (per[line.product] || 0) + line.qty;
      if (per[line.product] > mix.pp) return false;
    }
  }
  return true;
}

/** The group's gift lines are the entry's gift products, within its gift units, unlocked by count items. */
export function giftsFit(entry, gifts, count) {
  if (!gifts.length) return true;
  const ids = entry.gp || [];
  return gifts.every((line) => ids.includes(line.product)) && units(gifts) <= (Number(entry.gq) || 0) && count >= (Number(entry.gm) || 0);
}

/** Quantity tiers: the best tier the group's units reach; cheapest units first, as on the storefront. */
export function tierPrice(mt, paid, rate) {
  const each = [];
  paid.forEach((line) => { for (let i = 0; i < line.qty; i++) each.push(line.unit); });
  each.sort((a, b) => a - b);
  const sum = (list) => list.reduce((s, v) => s + v, 0);
  const full = sum(each);
  const tier = [...(mt.t || [])].sort((a, b) => b[0] - a[0]).find(([need]) => each.length >= Number(need));
  if (!tier) return full;
  const [size, value] = tier.map(Number);
  const sets = Math.floor(each.length / size);
  if (mt.r === 'percent') return full * (1 - Math.min(100, value) / 100);
  if (mt.r === 'free') return full - sum(each.slice(0, sets * value));
  return full - sum(each.slice(0, sets * size)) + sets * value * rate;
}

/** "2 × Pot Cola, 1 × Pot Cerise, 1 × Shaker (free)": what's inside the bundle line, for shoppers. */
export function itemList(lines, head) {
  const counts = new Map();
  // Paid items first, free gifts last.
  for (const line of [...lines.filter((l) => !l.gift), ...lines.filter((l) => l.gift)]) {
    if (line === head) continue;
    const name = line.name + (line.gift ? ' (free)' : '');
    counts.set(name, (counts.get(name) || 0) + line.qty);
  }
  return [...counts].map(([name, qty]) => `${qty} × ${name}`).join(', ').slice(0, 500);
}

// What the paid items should cost after the offer.
function offerPrice(paid, type, value, rate) {
  if (type === 'percentage') return paid * (1 - Math.min(100, value) / 100);
  if (type === 'amount') return Math.max(0, paid - value * rate);
  if (type === 'fixed_price') return Math.min(paid, value * rate);
  return paid;
}

/**
 * @param {CartTransformRunInput} input
 * @returns {CartTransformRunResult}
 */
export function cartTransformRun(input) {
  const bundles = input.cartTransform.metafield?.jsonValue?.bundles || [];
  if (!bundles.length) return {operations: []};

  const rate = Number(input.presentmentCurrencyRate) || 1;
  const groups = {};
  for (const line of input.cart.lines) {
    const tag = line.bundle?.value;
    if (!tag || line.merchandise.__typename !== 'ProductVariant') continue;
    (groups[tag] = groups[tag] || []).push({
      id: line.id,
      qty: line.quantity,
      gift: !!line.gift?.value,
      main: !!line.main?.value,
      parent: /^\d+$/.test(line.parent?.value || '') ? `gid://shopify/ProductVariant/${line.parent.value}` : null,
      v: line.version?.value || 'A',
      sub: !!line.sellingPlanAllocation,
      variant: line.merchandise.id,
      product: numericId(line.merchandise.product.id),
      name: line.merchandise.product.title + (line.merchandise.title && line.merchandise.title !== 'Default Title' ? ` – ${line.merchandise.title}` : ''),
      collections: (line.merchandise.product.inCollections || []).filter((c) => c.isMember).map((c) => c.collectionId),
      unit: Number(line.cost.amountPerQuantity.amount),
    });
  }

  const operations = [];
  for (let [tag, lines] of Object.entries(groups)) {
    const [bundleId, index] = tag.split('|');
    // A/B tests (G39): a test version's lines (_oo_v) use that version's entry (v).
    const bundle = bundles.find((b) => b.id === bundleId && (b.v || 'A') === lines[0].v);
    if (!bundle) continue;

    if (lines.some((line) => line.sub)) continue;
    const head = lines.find((line) => line.main);
    lines = lines.filter((line) => line !== head);
    // The main product's variant, as the line's name and photo only.
    const parent = !head && (lines.find((line) => line.parent) || {}).parent;
    const paid = lines.filter((line) => !line.gift);
    if (!paid.length || !head && !parent && lines.length < 2 && units(lines) < 2) continue;

    let target = null;
    let title = bundle.title;
    let main = paid[0];
    let single = false;
    const full = lines;
    if (index === 'm') {
      const mix = bundle.mix;
      if (mix && mixFits(mix, paid)) {
        const count = units(paid);
        if (!giftsFit(mix, lines.filter((line) => line.gift), count)) lines = paid;
        const tier = [...(mix.tiers || [])].sort((a, b) => b[0] - a[0]).find(([need]) => count >= need);
        // A box can have one price (an exact size), or a discount by number of items.
        target = mix.t === 'fixed' ? offerPrice(total(paid), 'fixed_price', Number(mix.v) || 0, rate) : offerPrice(total(paid), 'percentage', tier ? Number(tier[1]) : 0, rate);
      }
    } else if (index === 't') {
      const mt = bundle.mt;
      if (mt && paid.every((line) => (mt.p || []).includes(line.product))) {
        lines = paid;
        target = tierPrice(mt, paid, rate);
      }
    } else {
      const offer = (bundle.o || [])[Number(index)];
      const one = (bundle.q || [])[Number(index)];
      if (offer) {
        const ids = offer.p || [];
        // The pack is complete and holds nothing else.
        if (paid.every((line) => ids.includes(line.product)) && ids.every((id) => paid.some((line) => line.product === id))) {
          if (!giftsFit(offer, lines.filter((line) => line.gift), units(paid))) lines = paid;
          target = offerPrice(total(paid), offer.t, Number(offer.v) || 0, rate);
          title = offer.n || title;
          main = paid.find((line) => line.product === ids[0]) || main;
        }
      } else if (one && lines.length > 1 && paid.every((line) => line.product === paid[0].product) && units(paid) >= (Number(one.q) || 1)) {
        // One product (quantity breaks, variant offers) with its gifts, or in several variants.
        if (!giftsFit(one, lines.filter((line) => line.gift), units(paid))) lines = paid;
        if (lines.length > 1) {
          target = offerPrice(total(paid), one.t, Number(one.v) || 0, rate);
          // The line is the product itself (its name and photo), its units and gifts listed inside.
          title = null;
          single = true;
        }
      }
    }
    if (target === null) {
      // Doesn't meet its rule: only a main product's group still merges, at full price.
      if (!head && !parent) continue;
      lines = full;
      target = total(full) + (head ? head.unit * head.qty : 0);
    } else if (head) {
      target = bundle.pf === 'main' ? head.unit * head.qty : target;
    }
    if (head) {
      lines = [head, ...lines];
      main = head;
    }
    if (head || parent) title = null; // The line shows as the main product itself.

    const all = total(lines);
    const percent = all > 0 ? Math.max(0, Math.min(100, (1 - target / all) * 100)) : 0;
    operations.push({
      linesMerge: {
        cartLines: lines.map((line) => ({cartLineId: line.id, quantity: line.qty})),
        parentVariantId: parent || main.variant,
        // Keeps the bundle's tag on the merged line so orders are attributed to it.
        // _oo_tier tells the shipping discount which tier this pack is (free shipping as a tier reward).
        // il: a line property naming the items inside, so shoppers (and the order) see what was picked.
        attributes: [{key: '_oo_offer', value: bundle.id}, {key: '_oo_tier', value: `${bundle.id}|${index}`}, ...(bundle.v ? [{key: '_oo_v', value: bundle.v}] : []),
          ...(bundle.il ? [{key: bundle.il, value: itemList(lines, head)}] : [])],
        ...(title ? {title} : {}),
        ...(bundle.image && !head && !parent && !single ? {image: {url: bundle.image}} : {}),
        ...(percent > 0 ? {price: {percentageDecrease: {value: Math.round(percent * 100) / 100}}} : {}),
      },
    });
  }

  return {operations};
}
