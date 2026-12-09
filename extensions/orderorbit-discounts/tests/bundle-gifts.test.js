import { describe, test, expect } from "vitest";
import { cartLinesDiscountsGenerateRun, sign } from "../src/cart_lines_discounts_generate_run.js";

const line = (id, product, unit, extra = {}) => ({
  id: `gid://shopify/CartLine/${id}`,
  quantity: extra.qty || 1,
  offer: extra.offer ? { value: extra.offer } : null,
  bundle: extra.bundle ? { value: extra.bundle } : null,
  version: null,
  gift: extra.gift ? { value: "1" } : null,
  free: extra.free ? { value: extra.free } : null,
  units: extra.units ? { value: extra.units } : null,
  sellingPlanAllocation: null,
  cost: { amountPerQuantity: { amount: String(unit) } },
  merchandise: { __typename: "ProductVariant", id: `gid://shopify/ProductVariant/${product}0`, product: { id: `gid://shopify/Product/${product}`, inCollections: [] } },
});
const offer = { k: "bq", id: "bx", fk: "secret", o: [], fg: { m: { gp: ["7"], gq: 1 } } };
const run = (lines) => cartLinesDiscountsGenerateRun({
  presentmentCurrencyRate: "1", cart: { tests: null, lines },
  discount: { discountClasses: ["PRODUCT"], metafield: { jsonValue: { offers: [offer] } } },
}).operations;
const freed = (ops) => ops.flatMap((op) => op.productDiscountsAdd?.candidates || []).flatMap((c) => c.targets.map((t) => t.cartLine.id));

describe("gifts of a merged bundle", () => {
  const good = `bx|m|g|${sign("secret", "bx|m|g|gid://shopify/ProductVariant/90")}`;

  test("are free while the bundle line's signed _oo_free names their group", () => {
    const ops = run([line(1, 9, 40, { offer: "bx", free: good }), line(2, 7, 25, { bundle: "bx|m|g", gift: true, offer: "bx" })]);
    expect(freed(ops)).toEqual(["gid://shopify/CartLine/2"]);
  });

  test("aren't free without the bundle line, with a forged signature, or on another product", () => {
    const gift = line(2, 7, 25, { bundle: "bx|m|g", gift: true, offer: "bx" });
    expect(freed(run([gift]))).toEqual([]);
    expect(freed(run([line(1, 9, 40, { free: "bx|m|g|abc" }), gift]))).toEqual([]);
    expect(freed(run([line(1, 5, 40, { free: good }), gift]))).toEqual([]);
    expect(freed(run([line(1, 9, 40, { free: good }), line(3, 8, 99, { bundle: "bx|m|g", gift: true })]))).toEqual([]);
  });

  test("only up to the gift units", () => {
    const ops = run([line(1, 9, 40, { free: good }), line(2, 7, 25, { bundle: "bx|m|g", gift: true, qty: 3 })]);
    const c = ops.flatMap((op) => op.productDiscountsAdd?.candidates || [])[0];
    expect(c.targets[0].cartLine.quantity).toBe(1);
  });
});

describe("an expanded quantity offer line", () => {
  test("gets no bundle discount on top of the cart transform's price", () => {
    const q = { k: "bq", id: "qb", o: [{ q: 1, t: "percentage", v: 15 }] };
    const go = (extra) => cartLinesDiscountsGenerateRun({
      presentmentCurrencyRate: "1", cart: { tests: null, lines: [line(1, 1, 45, { bundle: "qb|0|g", ...extra })] },
      discount: { discountClasses: ["PRODUCT"], metafield: { jsonValue: { offers: [q] } } },
    }).operations;
    expect(freed(go({}))).toEqual(["gid://shopify/CartLine/1"]);
    expect(freed(go({ units: "3" }))).toEqual([]);
  });
});
