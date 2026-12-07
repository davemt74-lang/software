# VP3 Affiliate for Shopify
This is a custom-distribution app for one merchant. In the Shopify Dev Dashboard create a store-specific app and choose custom distribution. Connect the storefront hostname, its myshopify.com domain, client ID and app secret in VP3 Commerce → Affiliate stores. Download and extract the configured app from that connection.
With Shopify CLI installed and signed into the app owner account, run `shopify app deploy` in the extracted directory. Grant order access, install the released app using its custom distribution link, and enable **VP3 affiliate tracking** under Online Store → Themes → Customize → App embeds. Use the product ID from Shopify admin in the VP3 campaign and test a standard cart checkout from the VP3 affiliate link.
The embed carries the click in a Shopify cart attribute. Order events send only the fields required for product matching, USD merchandise and refund reconciliation. Accelerated checkouts that bypass the cart attribute cannot be attributed. Itemize partial merchandise refunds. A fully refunded order reverses the complete remaining commission. Shopify test orders do not post merchant liabilities.

## VP3-hosted installation

VP3 operators can also distribute a shared app. Use the hosted configuration in the source distribution, substitute the app client ID and your canonical HTTPS VP3 URLs, and deploy the configuration and theme extension with Shopify CLI. Set VP3_SHOPIFY_CLIENT_ID and VP3_SHOPIFY_CLIENT_SECRET on the VP3 server. Use the distribution supported for your pilot stores. A public App Store release requires separate Shopify submission and review.

Merchants then open Commerce → Affiliate stores → Connect Shopify, enter the myshopify.com shop domain, approve order access and enable the VP3 theme embed. VP3 verifies the storefront domain and registers each store’s webhook subscriptions at installation. The access token is used only during setup.
