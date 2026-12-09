import { describe, test, expect } from "vitest";
import { cartTransformRun, tierPrice, sign } from "../src/cart_transform_run.js";

const line = (id, tag, product, unit, extra = {}) => ({
  id: `gid://shopify/CartLine/${id}`,
  quantity: extra.qty || 1,
  bundle: { value: tag },
  version: null,
  gift: extra.gift ? { value: "1" } : null,
  main: extra.main ? { value: "1" } : null,
  parent: extra.parent ? { value: extra.parent } : null,
  units: extra.units ? { value: extra.units } : null,
  gifts: extra.gifts ? { value: extra.gifts } : null,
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

  test("gifts stay their own lines; the bundle line says they're earned, signed", () => {
    const box = { id: "bx", fk: "secret", mix: { p: ["1", "2"], tiers: [[3, 10]], gp: ["7"], gq: 1, gm: 3 } };
    const ops = run([box], [line(1, "bx|m|g", 1, 10, { qty: 2, parent: "90" }), line(7, "bx|m|g", 7, 25, { gift: true }), line(2, "bx|m|g", 2, 10, { parent: "90" })]);
    expect(ops).toHaveLength(1);
    expect(ops[0].linesMerge.cartLines.map((l) => l.cartLineId)).toEqual(["gid://shopify/CartLine/1", "gid://shopify/CartLine/2"]);
    expect(pct(ops[0])).toBeCloseTo(10, 2);
    const free = ops[0].linesMerge.attributes.find((a) => a.key === "_oo_free").value;
    expect(free).toBe(`bx|m|g|${sign("secret", "bx|m|g|gid://shopify/ProductVariant/90")}`);
    expect(free.split("|")[3]).not.toBe(sign("other", "bx|m|g|gid://shopify/ProductVariant/90"));
    // Not enough items to unlock the gift (gm 3): no _oo_free, so the gift isn't free.
    const short = run([{ ...box, mix: { ...box.mix, tiers: [[2, 10]] } }], [line(1, "bx|m|h", 1, 10, { parent: "90" }), line(7, "bx|m|h", 7, 25, { gift: true }), line(2, "bx|m|h", 2, 10, { parent: "90" })]);
    expect(short[0].linesMerge.attributes.some((a) => a.key === "_oo_free")).toBe(false);
  });

  test("a quantity offer of separate lines isn't touched", () => {
    const b = { id: "qb", q: [{ q: 3, t: "percentage", v: 15, gv: ["70"], gq: 1 }] };
    expect(run([b], [line(1, "qb|0|g", 1, 10, { qty: 3 }), line(2, "qb|0|g", 7, 5, { gift: true })])).toHaveLength(0);
  });

  test("a quantity offer line with gifts expands into its units at the offer price and the gifts at $0", () => {
    const b = { id: "qb", q: [{ q: 3, t: "percentage", v: 15, gv: ["70", "80"], gq: 2 }] };
    const ops = run([b], [line(1, "qb|0|g", 1, 45.31, { units: "3", gifts: "70:1,80:1" })]);
    expect(ops).toEqual([{ lineExpand: { cartLineId: "gid://shopify/CartLine/1", expandedCartItems: [
      { merchandiseId: "gid://shopify/ProductVariant/10", quantity: 3, price: { adjustment: { fixedPricePerUnit: { amount: "38.51" } } } },
      { merchandiseId: "gid://shopify/ProductVariant/70", quantity: 1, price: { adjustment: { fixedPricePerUnit: { amount: "0.00" } } } },
      { merchandiseId: "gid://shopify/ProductVariant/80", quantity: 1, price: { adjustment: { fixedPricePerUnit: { amount: "0.00" } } } },
    ] } }]);
    // Gifts that aren't the offer's, or too many: the units still get the offer price, without gifts.
    expect(run([b], [line(1, "qb|0|g", 1, 45.31, { units: "3", gifts: "99:1" })])[0].lineExpand.expandedCartItems).toHaveLength(1);
    expect(run([b], [line(1, "qb|0|g", 1, 45.31, { units: "3", gifts: "70:3" })])[0].lineExpand.expandedCartItems).toHaveLength(1);
    // Fewer units than the offer: not expanded.
    expect(run([b], [line(1, "qb|0|g", 1, 45.31, { units: "2", gifts: "70:1" })])).toHaveLength(0);
  });

  test("the bundle line lists what's inside under the merchant's label", () => {
    const ops = run([{ ...mt, il: "Flavours" }], [line(1, "mt|t|a", 1, 33.95, { qty: 2, parent: "90" }), line(2, "mt|t|a", 2, 33.95, { parent: "90", variant: "Large" })]);
    expect(ops[0].linesMerge.attributes).toContainEqual({ key: "Flavours", value: "2 × Pot 1, 1 × Pot 2 – Large" });
  });

  test("tier rules match the storefront", () => {
    const paid = [{ unit: 10, qty: 2 }, { unit: 4, qty: 1 }];
    expect(tierPrice({ r: "free", t: [[3, 1]] }, paid, 1)).toBe(20);
    expect(tierPrice({ r: "percent", t: [[2, 10]] }, paid, 1)).toBeCloseTo(21.6);
    expect(tierPrice({ r: "fixed", t: [[2, 15]] }, paid, 1)).toBe(25);
  });
});
