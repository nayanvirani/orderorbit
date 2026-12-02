/*
 * Data for the account blocks: the published blocks (a shop metafield) and the signed-in
 * customer's orders, both from the Customer Account API; product links from the Storefront API.
 */

// The app's own namespace on the shop ($app:account, written by Growvia).
const NAMESPACE = 'app--429536804865';
const API = 'shopify://customer-account/api/2026-07/graphql.json';

const ORDER_FIELDS = `
  id name processedAt cancelledAt fulfillmentStatus statusPageUrl
  totalPrice { amount currencyCode }
  lineItems(first: 25) { nodes { title quantity variantId productId image { url } } }
  fulfillments(first: 5) { nodes { status latestShipmentStatus estimatedDeliveryAt trackingInformation { company number url } } }
`;

async function customerApi(query, variables) {
  const response = await fetch(API, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ query, variables: variables || {} }),
  });
  const json = await response.json();
  if (json.errors && json.errors.length && (!json.data || Object.values(json.data).every((v) => v == null))) throw new Error(json.errors.map((e) => e.message).join('; '));
  return json.data || {};
}

let payloadPromise = null;

/** The published account blocks ({ experiences, shop_url, currency }) or null. */
export function loadPayload() {
  if (!payloadPromise) {
    payloadPromise = customerApi(`query { shop { metafield(namespace: "${NAMESPACE}", key: "account") { value } } }`)
      .then((data) => {
        const value = data.shop && data.shop.metafield && data.shop.metafield.value;
        return value ? JSON.parse(value) : null;
      })
      .catch(() => null);
  }
  return payloadPromise;
}

/** The customer's id, first name and latest orders (newest first). */
export async function loadCustomer() {
  const data = await customerApi(`query { customer { id firstName orders(first: 50, sortKey: PROCESSED_AT, reverse: true) { nodes { ${ORDER_FIELDS} } } } }`);
  const customer = data.customer || {};
  return { id: customer.id || '', firstName: customer.firstName || '', orders: (customer.orders && customer.orders.nodes) || [] };
}

/** One order by id. */
export async function loadOrder(id) {
  const data = await customerApi(`query ($id: ID!) { order(id: $id) { ${ORDER_FIELDS} } }`, { id });
  return data.order || null;
}

/**
 * Product documents for an order (G42): Growvia saves the links in an app-owned order metafield.
 * Asked separately and never fatal, so the blocks work the same without it.
 */
export async function loadDocuments(id) {
  try {
    const data = await customerApi(`query ($id: ID!) { order(id: $id) { metafield(namespace: "${NAMESPACE}", key: "documents") { value } } }`, { id });
    const value = data.order && data.order.metafield && data.order.metafield.value;
    const list = value ? JSON.parse(value) : [];
    return Array.isArray(list) ? list.filter((d) => d && d.url && /^https:\/\//.test(d.url)) : [];
  } catch (e) {
    return [];
  }
}

/** Product handles, links and images for product ids (Storefront API). */
export async function loadProducts(ids) {
  const unique = Array.from(new Set((ids || []).filter(Boolean))).slice(0, 20);
  if (!unique.length || !shopify.query) return {};
  try {
    const result = await shopify.query(
      'query ($ids: [ID!]!) { nodes(ids: $ids) { ... on Product { id handle title onlineStoreUrl featuredImage { url } } } }',
      { variables: { ids: unique } },
    );
    const map = {};
    ((result.data && result.data.nodes) || []).forEach((n) => {
      if (n && n.id) map[n.id] = { handle: n.handle, url: n.onlineStoreUrl, title: n.title, image: n.featuredImage && n.featuredImage.url };
    });
    return map;
  } catch (e) {
    return {};
  }
}

export function track(exp, event, extra) {
  try {
    shopify.analytics.publish('growvia_event', Object.assign({
      event: 'growvia:' + event, experience_id: exp.id, experience_type: exp.type, template_id: exp.template, version: exp.version,
      // A/B test and version (G39), so results count this customer's actions for their version.
      experiment_id: exp.x ? exp.x.id : undefined, variant: exp.xv,
    }, extra || {}));
  } catch (e) {
    /* analytics not available here */
  }
}

/**
 * Order files: the signed-in customer's files for this order, from Growvia's server. Shopify's
 * session token says who the customer is; the server checks the order is theirs, the email and the
 * order number. Download links work for a few minutes, so the list is asked for again before then.
 */
/** Order progress: { shipped, tracking } for the signed-in customer's order, from Growvia's server. */
export async function loadShipping(api, orderId) {
  if (!api || !/^https:\/\//.test(api) || !orderId) return null;
  try {
    const token = await shopify.sessionToken.get();
    const response = await fetch(api, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', Authorization: 'Bearer ' + token },
      body: JSON.stringify({ order_id: orderId }),
    });
    return response.ok ? await response.json() : null;
  } catch (e) {
    return null;
  }
}

export async function loadOrderFiles(api, order) {
  if (!api || !/^https:\/\//.test(api) || !order) return null;
  try {
    const token = await shopify.sessionToken.get();
    const response = await fetch(api, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', Authorization: 'Bearer ' + token },
      body: JSON.stringify({ order_id: order.id, order_name: order.name }),
    });
    if (!response.ok) return null;
    const json = await response.json();
    return Array.isArray(json.items) ? json.items : [];
  } catch (e) {
    return null;
  }
}
