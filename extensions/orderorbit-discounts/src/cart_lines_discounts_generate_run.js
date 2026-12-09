import {DiscountClass, OrderDiscountSelectionStrategy, ProductDiscountSelectionStrategy} from '../generated/api';

/**
 * OrderOrbit offers. One automatic discount per store runs this function; its
 * "offers" metafield lists every live quantity break, BOGO, upsell and free
 * gift (written by the app on publish). Bundles are priced by the OrderOrbit
 * cart transform instead. Offers are applied in priority
 * order and each cart line gets at most one OrderOrbit discount.
 *
 * Offer shapes (product ids are numeric strings, money in shop currency):
 *   tiers  { id, p (empty = every product), x (products never included), tiers: [[quantity, percent], ...] }
 *   bogo   { id, p, g (empty = same as p), bq, gq, v, once }
 *   bq     { id, o: [ null | { q, t: "percentage"|"amount"|"fixed_price"|"none", v, g } ],
 *            fk (key signing _oo_free), fg: { "<offer index>"|"m": { gp, gq } } gifts of merged groups }
 *          one-product bundle offers: lines tagged _oo_bundle = "<id>|<offer index>|<group>";
 *          the group gets the offer price once it holds q items, and up to g gift lines
 *          (_oo_gift) of the gift products gp in the group are free. Entries with s = 1 are packs (p = their product ids,
 *          all required) and apply only to groups bought on a subscription: those can't be merged
 *          by the cart transform. mix: { p, tiers: [[count, percent], ...], gp, gq, gm } prices mix & match
 *          groups ("<id>|m|<group>") bought on a subscription the same way; up to gq gift units of
 *          the products gp are free once the box holds gm items.
 *   pg     { id, by: "value"|"count", m: [{ t, r: "gift"|"choice"|"shipping"|"percent"|"amount", v, q }] }
 *          progressive gifts: gift lines carry _oo_offer = id and _oo_gift = milestone index and are
 *          free (up to q units) once the milestone is reached; the best reached order discount applies
 *          to the rest of the order. Gifts never count toward their own milestones.
 *   mt     { id, r: "free"|"percent"|"fixed", t: [[count, value], ...], p }
 *          mix and match quantity tiers: lines tagged _oo_bundle = "<id>|t|<group>" of the products p.
 *          The best tier reached by the group's total quantity applies: free = the cheapest "value"
 *          units are free for each full set of "count"; percent = "value"% off every item; fixed =
 *          each full set of the cheapest items costs "value" (shop currency), extra items pay full price.
 *   upsell { id, v }          lines added by the widget carry _oo_offer = id
 *   gift   { id, th: [amounts] } lines added by the widget carry _oo_offer = id
 *
 * A/B tests (G39): lines added from a test version carry _oo_v = "B" or "C"; that version's entries
 * have v = "B" or "C" and apply only to its lines (lines without _oo_v are version A). Progressive
 * gifts rewards that aren't lines (order discounts) follow the cart attribute _oo_x = "<id>:B;<id>:C",
 * the shopper's versions: an entry applies only when it is the shopper's version of that offer.
 *
 * @typedef {import("../generated/api").CartInput} RunInput
 * @typedef {import("../generated/api").CartLinesDiscountsGenerateRunResult} CartLinesDiscountsGenerateRunResult
 */

/** Same signature as the cart transform's sign(): checks a bundle line's _oo_free. */
export function sign(key, text) {
  let a = 0x811c9dc5, b = 0x9747b28c;
  for (const ch of `${key}|${text}|${key}`) {
    const c = ch.charCodeAt(0);
    a = Math.imul(a ^ c, 16777619);
    b = Math.imul(b ^ c, 0x5bd1e995);
    b ^= b >>> 15;
  }
  return (a >>> 0).toString(36) + (b >>> 0).toString(36);
}

const numericId = (gid) => String(gid || '').split('/').pop();
const sameVersion = (line, offer) => (line.v || 'A') === (offer.v || 'A');
// The shopper's version of each test (cart attribute _oo_x), A when not in a test.
function testVersions(value) {
  const map = {};
  String(value || '').split(';').forEach((pair) => { const [id, v] = pair.split(':'); if (id && v) map[id] = v; });
  return map;
}

function percent(value) {
  return {percentage: {value: Math.min(100, Math.max(0, Number(value) || 0))}};
}

function candidate(message, targets, value) {
  return {message, targets: targets.map(({line, quantity}) => ({cartLine: quantity ? {id: line.id, quantity} : {id: line.id}})), value};
}

// Cheapest units first, so "get" and gift rewards discount the lowest-priced items.
function takeUnits(lines, count) {
  const targets = [];
  for (const line of [...lines].sort((a, b) => a.unit - b.unit)) {
    if (count <= 0) break;
    const quantity = Math.min(line.qty, count);
    targets.push({line, quantity: quantity < line.qty ? quantity : null});
    count -= quantity;
  }
  return targets;
}

const units = (lines) => lines.reduce((sum, line) => sum + line.qty, 0);

// Mix & match and build-your-own box: allowed products (p) or collections (c), size (min, max) and limit per product (pp).
function mixFits(mix, paid) {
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

const RULES = {
  mt(offer, lines, rate) {
    const groups = {};
    lines.forEach((line) => {
      if (line.bundle && line.bundle.indexOf(offer.id + '|t|') === 0 && !line.gift && sameVersion(line, offer) && (offer.p || []).includes(line.product)) {
        (groups[line.bundle] = groups[line.bundle] || []).push(line);
      }
    });
    const found = [];
    for (const group of Object.values(groups)) {
      const count = units(group);
      const tier = [...(offer.t || [])].sort((a, b) => b[0] - a[0]).find(([need]) => count >= Number(need));
      if (!tier) continue;
      const [size, value] = tier.map(Number);
      if (offer.r === 'percent') {
        found.push(candidate(offer.m || `${value}% off`, group.map((line) => ({line})), percent(value)));
      } else if (offer.r === 'free') {
        const free = Math.floor(count / size) * value;
        if (free > 0) found.push(candidate(offer.m || 'Free items', takeUnits(group, free), percent(100)));
      } else if (offer.r === 'fixed') {
        const sets = Math.floor(count / size);
        const targets = takeUnits(group, sets * size);
        const total = targets.reduce((sum, {line, quantity}) => sum + line.unit * (quantity || line.qty), 0);
        const pct = total > 0 ? (1 - (sets * value * rate) / total) * 100 : 0;
        if (pct > 0) found.push(candidate(offer.m || `${size} for a set price`, targets, percent(Math.round(pct * 10000) / 10000)));
      }
    }
    return found;
  },

  tiers(offer, lines) {
    const ids = offer.p || [];
    const excluded = offer.x || [];
    const tiers = (offer.tiers || []).filter(([, pct]) => Number(pct) > 0).sort((a, b) => b[0] - a[0]);
    const byProduct = {};
    lines.filter((line) => !excluded.includes(line.product) && (!ids.length || ids.includes(line.product))).forEach((line) => {
      (byProduct[line.product] = byProduct[line.product] || []).push(line);
    });
    return Object.values(byProduct).map((group) => {
      const tier = tiers.find(([quantity]) => units(group) >= Number(quantity));
      return tier ? candidate(offer.m || `Buy ${tier[0]}, save ${tier[1]}%`, group.map((line) => ({line})), percent(tier[1])) : null;
    }).filter(Boolean);
  },

  bogo(offer, lines) {
    const buyIds = offer.p || [];
    const getIds = offer.g && offer.g.length ? offer.g : buyIds;
    const bq = Math.max(1, Number(offer.bq) || 1);
    const gq = Math.max(1, Number(offer.gq) || 1);
    const same = getIds.length === buyIds.length && getIds.every((id) => buyIds.includes(id));
    let free;
    let pool;
    if (same) {
      pool = lines.filter((line) => buyIds.includes(line.product));
      free = Math.floor(units(pool) / (bq + gq)) * gq;
    } else {
      const buy = lines.filter((line) => buyIds.includes(line.product) && !getIds.includes(line.product));
      pool = lines.filter((line) => getIds.includes(line.product));
      free = Math.min(Math.floor(units(buy) / bq) * gq, units(pool));
    }
    if (offer.once) free = Math.min(free, gq);
    if (free <= 0 || !pool.length) return null;
    return [candidate(offer.m || 'Buy more, get more', takeUnits(pool, free), percent(offer.v || 100))];
  },

  bq(offer, lines, rate, all = lines) {
    // Groups the cart transform merged into a bundle line that earned its gifts: that line carries
    // _oo_free = "<group tag>|<signature>", signed with the bundle's key so it can't be written by hand.
    const earned = new Set();
    (all || []).forEach((line) => {
      const at = line.free ? line.free.lastIndexOf('|') : -1;
      const tag = at > 0 ? line.free.slice(0, at) : '';
      if (offer.fk && tag.indexOf(offer.id + '|') === 0 && line.free.slice(at + 1) === sign(offer.fk, `${tag}|${line.variant}`)) earned.add(tag);
    });
    const groups = {};
    lines.forEach((line) => {
      if (line.bundle && !line.expanded && line.bundle.indexOf(offer.id + '|') === 0 && sameVersion(line, offer)) (groups[line.bundle] = groups[line.bundle] || []).push(line);
    });
    const found = [];
    for (const [tag, group] of Object.entries(groups)) {
      const index = tag.split('|')[1];
      if (earned.has(tag)) {
        // Its paid items are in the bundle line (priced by the cart transform): only the gifts are left here.
        const fg = (offer.fg || {})[index];
        const gifts = group.filter((line) => line.gift && fg && (fg.gp || []).includes(line.product));
        if (gifts.length && fg.gq) found.push(candidate('Free gift', takeUnits(gifts, Number(fg.gq)), percent(100)));
        continue;
      }
      const paid = group.filter((line) => !line.gift);
      const subscribed = group.some((line) => line.sub);
      if (index === 'm') {
        // Mix & match or a build-your-own box on a subscription: the best tier reached (or the box price),
        // for allowed products, within the box's size and limit per product.
        const mix = offer.mix;
        if (!mix || !subscribed || !mixFits(mix, paid)) continue;
        const total = paid.reduce((sum, line) => sum + line.unit * line.qty, 0);
        const tier = [...(mix.tiers || [])].sort((a, b) => b[0] - a[0]).find(([need]) => units(paid) >= Number(need));
        const pct = mix.t === 'fixed' ? (total > 0 ? Math.max(0, 1 - (Number(mix.v) * rate) / total) * 100 : 0) : tier ? Number(tier[1]) : 0;
        if (pct > 0) found.push(candidate(offer.m || 'Bundle discount', paid.map((line) => ({line})), percent(Math.round(pct * 100) / 100)));
        const boxGifts = group.filter((line) => line.gift && (mix.gp || []).includes(line.product));
        if (boxGifts.length && mix.gq && units(paid) >= (Number(mix.gm) || 0)) found.push(candidate('Free gift', takeUnits(boxGifts, Number(mix.gq)), percent(100)));
        continue;
      }
      const o = (offer.o || [])[Number(index)];
      if (!o) continue;
      // Packs: only on a subscription (otherwise the cart transform prices them), and complete.
      if (o.s && (!subscribed || !(o.p || []).every((id) => paid.some((line) => line.product === id)) || !paid.every((line) => (o.p || []).includes(line.product)))) continue;
      if (units(paid) < (Number(o.q) || 1)) continue;
      const total = paid.reduce((sum, line) => sum + line.unit * line.qty, 0);
      const v = Number(o.v) || 0;
      const pct = o.t === 'percentage' ? v
        : o.t === 'amount' && total > 0 ? (v * rate / total) * 100
          : o.t === 'fixed_price' && total > 0 ? Math.max(0, 1 - (v * rate) / total) * 100
            : 0;
      if (pct > 0) found.push(candidate(offer.m || 'Bundle discount', paid.map((line) => ({line})), percent(Math.round(pct * 100) / 100)));
      const gifts = group.filter((line) => line.gift && (o.gp || []).includes(line.product));
      if (o.g && gifts.length) found.push(candidate('Free gift', takeUnits(gifts, Number(o.g)), percent(100)));
    }
    return found;
  },

  pg(offer, lines, rate, all, out, versions) {
    if ((versions[offer.id] || 'A') !== (offer.v || 'A')) return [];
    const isGift = (line) => line.offer === offer.id && line.giftIndex !== null;
    const paid = all.filter((line) => !isGift(line));
    const progress = offer.by === 'count' ? units(paid) : paid.reduce((sum, line) => sum + line.unit * line.qty, 0);
    const reached = (m) => progress >= Number(m.t) * (offer.by === 'count' ? 1 : rate);
    const found = [];
    (offer.m || []).forEach((m, i) => {
      if ((m.r !== 'gift' && m.r !== 'choice') || !reached(m)) return;
      const gifts = lines.filter((line) => isGift(line) && Number(line.giftIndex) === i);
      if (gifts.length) found.push(candidate(offer.n || 'Free gift', takeUnits(gifts, Number(m.q) || 1), percent(100)));
    });
    // The highest order discount reached.
    const order = (offer.m || []).filter((m) => (m.r === 'percent' || m.r === 'amount') && reached(m)).pop();
    if (order && out) {
      out.order.push({
        message: offer.n || 'Reward unlocked',
        targets: [{orderSubtotal: {excludedCartLineIds: all.filter(isGift).map((line) => line.id)}}],
        value: order.r === 'percent' ? percent(order.v) : {fixedAmount: {amount: (Number(order.v) * rate).toFixed(2)}},
      });
    }
    return found;
  },

  upsell(offer, lines) {
    const tagged = lines.filter((line) => line.offer === offer.id);
    return tagged.length && Number(offer.v) ? [candidate(offer.m || 'Special offer', tagged.map((line) => ({line})), percent(offer.v))] : null;
  },

  gift(offer, lines, rate, all) {
    const gifts = lines.filter((line) => line.offer === offer.id);
    if (!gifts.length) return null;
    // Gifts don't count toward their own threshold.
    const spend = all.filter((line) => line.offer !== offer.id).reduce((sum, line) => sum + line.unit * line.qty, 0);
    const reached = (offer.th || []).filter((amount) => spend >= Number(amount) * rate).length;
    return reached ? [candidate(offer.m || 'Free gift', takeUnits(gifts, reached), percent(100))] : null;
  },
};

/**
 * @param {RunInput} input
 * @returns {CartLinesDiscountsGenerateRunResult}
 */
export function cartLinesDiscountsGenerateRun(input) {
  const offers = input.discount.metafield?.jsonValue?.offers || [];
  const classes = input.discount.discountClasses;
  if (!offers.length || (!classes.includes(DiscountClass.Product) && !classes.includes(DiscountClass.Order))) {
    return {operations: []};
  }

  const rate = Number(input.presentmentCurrencyRate) || 1;
  const all = input.cart.lines
    .filter((line) => line.merchandise.__typename === 'ProductVariant')
    .map((line) => ({
      id: line.id,
      qty: line.quantity,
      product: numericId(line.merchandise.product.id),
      collections: (line.merchandise.product.inCollections || []).filter((c) => c.isMember).map((c) => c.collectionId),
      offer: line.offer?.value || null,
      bundle: line.bundle?.value || null,
      v: line.version?.value || null,
      gift: !!line.gift?.value,
      giftIndex: line.gift?.value ?? null,
      sub: !!line.sellingPlanAllocation,
      free: line.free?.value || null,
      // A quantity offer line the cart transform expanded (it priced it): no bundle discount on top.
      expanded: !!line.units?.value,
      variant: line.merchandise.id,
      unit: Number(line.cost.amountPerQuantity.amount),
    }));

  const versions = testVersions(input.cart.tests?.value);
  const used = new Set();
  const candidates = [];
  const out = {order: []};
  for (const offer of offers) {
    const rule = RULES[offer.k];
    if (!rule) continue;
    const open = all.filter((line) => !used.has(line.id));
    for (const found of rule(offer, open, rate, all, out, versions) || []) {
      found.targets.forEach((target) => used.add(target.cartLine.id));
      candidates.push(found);
    }
  }

  const operations = [];
  if (candidates.length && classes.includes(DiscountClass.Product)) {
    operations.push({productDiscountsAdd: {candidates, selectionStrategy: ProductDiscountSelectionStrategy.All}});
  }
  if (out.order.length && classes.includes(DiscountClass.Order)) {
    operations.push({orderDiscountsAdd: {candidates: out.order, selectionStrategy: OrderDiscountSelectionStrategy.First}});
  }
  return {operations};
}
