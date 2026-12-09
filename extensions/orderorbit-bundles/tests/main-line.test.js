import { describe, test, expect } from "vitest";
import { cartTransformRun, tierPrice } from "../src/cart_transform_run.js";

const line = (id, tag, product, unit, extra = {}) => ({
  id: `gid://shopify/CartLine/${id}`,
  quantity: extra.qty || 1,
  bundle: { value: tag },
  version: null,
  gift: extra.gift ? { value: "1" } : null,
  main: extra.main ? { value: "1" } : null,
  parent: extra.parent ? { value: extra.parent } : null,
  sellingPlanAllocation: null,
  cost: { amountPerQuantity: { amount: String(unit) } },
  merchandise: { __typename: "ProductVariant", id: `gid://shopify/ProductVariant/${product}0`, title: extra.variant || "Default Title", product: { id: `gid://shopify/Product/${product}`, title: `Pot ${product}`, inCollections: [] } },
});
const run = (bundles, lines) => cartTransformRun({ presentmentCurrencyRate: "1", cart: { lines }, cartTransform: { metafield: { jsonValue: { bundles } } } }).operations;
const pct = (op) => (op.linesMerge || op).price?.percentageDecrease.value || 0;

describe("bundle lines", () => {
  const mt = { id: "mt", mt: { p: ["1", "2"], r: "fixed", t: [[3, 99], [6, 179]] } };
  const picks = (tag) => [line(1, tag, 1, 33.95, { qty: 2 }), line(2, tag, 2, 33.95)];

  test("priced from the items, the main product only names the line and isn't one of its items", () => {
    const ops = run([mt], [line(1, "mt|t|a", 1, 33.95, { qty: 2, parent: "90" }), line(2, "mt|t|a", 2, 33.95, { parent: "90" })]);
    expect(ops).toHaveLength(1);
    const op = ops[0].linesMerge;
    expect(op.parentVariantId).toBe("gid://shopify/ProductVariant/90");
    expect(op.cartLines).toHaveLength(2);
    expect(op.title).toBeUndefined();
    expect(op.image).toBeUndefined();
    expect(pct(op)).toBeCloseTo((1 - 99 / 101.85) * 100, 1);
    // One item outside the rule still sits under the main product, at full price.
    const one = run([mt], [line(1, "mt|t|b", 1, 33.95, { parent: "90" })]);
    expect(one).toHaveLength(1);
    expect(one[0].linesMerge.price).toBeUndefined();
  });

  test("quantity tiers merge under the main product, priced from the items", () => {
    const ops = run([mt], [line(9, "mt|t|a", 9, 159.8, { main: true }), ...picks("mt|t|a")]);
    expect(ops).toHaveLength(1);
    const op = ops[0].linesMerge;
    expect(op.parentVariantId).toBe("gid://shopify/ProductVariant/90");
    expect(op.cartLines.map((l) => l.cartLineId)[0]).toBe("gid://shopify/CartLine/9");
    expect(op.title).toBeUndefined();
    // 3 items for 99 out of 159.80 + 101.85: the main product is free.
    expect(pct(op)).toBeCloseTo((1 - 99 / (159.8 + 101.85)) * 100, 1);
  });

  test("priced as the main product, the items are free", () => {
    const ops = run([{ ...mt, pf: "main" }], [line(9, "mt|t|a", 9, 159.8, { main: true }), ...picks("mt|t|a")]);
    expect(pct(ops[0])).toBeCloseTo((1 - 159.8 / (159.8 + 101.85)) * 100, 1);
  });

  test("items outside the pool still merge under the main product, at full price", () => {
    const ops = run([mt], [line(9, "mt|t|a", 9, 159.8, { main: true }), line(5, "mt|t|a", 5, 20)]);
    expect(ops).toHaveLength(1);
    expect(ops[0].linesMerge.price).toBeUndefined();
  });

  test("a quantity offer and its gifts become one line", () => {
    const b = { id: "qb", title: "Bundle", q: [{ q: 1, t: "none" }, { q: 3, t: "percentage", v: 15, n: "Buy 3", gp: ["7"], gq: 2 }] };
    const ops = run([b], [line(1, "qb|1|g", 1, 45.31, { qty: 3 }), line(2, "qb|1|g", 7, 34.95, { gift: true }), line(3, "qb|1|g", 8, 39.95, { gift: true })]);
    // Gift 8 isn't one of the offer's gift products, so the gifts don't fit: the paid line alone doesn't merge.
    expect(ops).toHaveLength(0);
    const ok = run([{ ...b, q: [null, { ...b.q[1], gp: ["7", "8"] }] }], [line(1, "qb|1|g", 1, 45.31, { qty: 3 }), line(2, "qb|1|g", 7, 34.95, { gift: true }), line(3, "qb|1|g", 8, 39.95, { gift: true })]);
    expect(ok).toHaveLength(1);
    expect(ok[0].linesMerge.title).toBeUndefined();
    expect(ok[0].linesMerge.parentVariantId).toBe("gid://shopify/ProductVariant/10");
    expect(pct(ok[0])).toBeCloseTo((1 - 45.31 * 3 * 0.85 / (45.31 * 3 + 34.95 + 39.95)) * 100, 1);
  });

  test("a quantity offer of one line stays a normal line", () => {
    expect(run([{ id: "qb", q: [{ q: 3, t: "percentage", v: 15 }] }], [line(1, "qb|0|g", 1, 10, { qty: 3 })])).toHaveLength(0);
  });

  test("the bundle line lists what's inside under the merchant's label", () => {
    const ops = run([{ ...mt, il: "Flavours" }], [line(1, "mt|t|a", 1, 33.95, { qty: 2, parent: "90" }), line(2, "mt|t|a", 2, 33.95, { parent: "90", variant: "Large" })]);
    expect(ops[0].linesMerge.attributes).toContainEqual({ key: "Flavours", value: "2 × Pot 1, 1 × Pot 2 – Large" });
    const gifts = run([{ id: "qb", il: "Items", q: [{ q: 3, t: "none", gp: ["7"], gq: 1 }] }], [line(1, "qb|0|g", 1, 10, { qty: 3 }), line(2, "qb|0|g", 7, 5, { gift: true })]);
    expect(gifts[0].linesMerge.attributes).toContainEqual({ key: "Items", value: "3 × Pot 1, 1 × Pot 7 (free)" });
    // Gifts added before the product still come last.
    const first = run([{ id: "qb", il: "Items", q: [{ q: 3, t: "none", gp: ["7"], gq: 1 }] }], [line(2, "qb|0|g", 7, 5, { gift: true }), line(1, "qb|0|g", 1, 10, { qty: 3 })]);
    expect(first[0].linesMerge.attributes).toContainEqual({ key: "Items", value: "3 × Pot 1, 1 × Pot 7 (free)" });
    expect(first[0].linesMerge.parentVariantId).toBe("gid://shopify/ProductVariant/10");
    expect(run([mt], [line(1, "mt|t|a", 1, 33.95, { qty: 3, parent: "90" })])[0].linesMerge.attributes.map((a) => a.key)).toEqual(["_oo_offer", "_oo_tier"]);
  });

  test("tier rules match the storefront", () => {
    const paid = [{ unit: 10, qty: 2 }, { unit: 4, qty: 1 }];
    expect(tierPrice({ r: "free", t: [[3, 1]] }, paid, 1)).toBe(20);
    expect(tierPrice({ r: "percent", t: [[2, 10]] }, paid, 1)).toBeCloseTo(21.6);
    expect(tierPrice({ r: "fixed", t: [[2, 15]] }, paid, 1)).toBe(25);
  });
});
