# Pixel Boutique: agent readiness

A WordPress must-use plugin that addresses the ten agent-readiness findings for pixelboutique.ci. It is a sibling of `xaci-agent-ready/` (Xiaomi Abidjan) but holds no Xiaomi data: every business fact starts empty and is published only once it is set.

## Install

1. Copy the `pixelboutique-agent-ready/` folder into the site's `wp-content/mu-plugins/`.
2. Fill in the business facts (see "Configure" below). Until then, the plugin still serves the tools, server card, sitemap and Markdown, but it omits address, phone, email, hours and sameAs.
3. Check the physical `llms.txt` at the document root. The web server serves it before WordPress runs, so the plugin's `/llms.txt` route cannot take over while it exists. Remove it, and disable any generator plugin that recreates it.
4. Purge the caches. Make sure the cache honours `Vary: Accept`, or bypasses the cache for `Accept: text/markdown`.

## Configure

Set the facts with a filter, for example in a small site plugin or the theme's `functions.php`:

```php
add_filter('xpb_ar_business', static function (array $b): array {
    $b['description'] = 'Boutique spécialisée en ...';
    $b['address'] = [
        'streetAddress'   => '...',
        'addressLocality' => '...',
        'addressRegion'   => '...',
        'addressCountry'  => 'CI',
    ];
    $b['telephone'] = '+225...';
    $b['email']     = '...';
    $b['hours']     = '...';
    $b['currency']  = 'XOF';
    $b['sameAs']    = ['https://...'];
    return $b;
});
```

Set the page paths if the slugs differ from the defaults (`/about/`, `/terms/`, `/contact/`, `/shop/`):

```php
add_filter('xpb_ar_paths', static fn(array $p): array => ['about' => '/a-propos/', 'terms' => '/cgv/'] + $p);
```

## What each item maps to

| # | Finding | Where it is handled |
|---|---------|---------------------|
| 1 | Contact details machine-readable | Address, telephone, email and hours go into the Yoast Organization/LocalBusiness node, and into the Markdown and `get_store_info`. Only filled fields are output. |
| 2 | About and terms linked | Homepage footer links to the About and Terms pages. `/about` and `/terms` redirect (301) to the configured pages. |
| 3 | WebMCP tools | Footer script calls `navigator.modelContext.registerTool()` for `search_products`, `list_product_categories` and `get_store_info`. Does nothing if the browser has no `modelContext`. |
| 4 | MCP server card | `/.well-known/mcp/server-card.json` with name, version, endpoint, capabilities and tools. |
| 5 | Content-Signal | `robots.txt` gets `Content-Signal: search=yes, ai-train=no` in the `User-agent: *` group. |
| 6 | One `<h1>` | If the theme outputs no `<h1>` on the homepage, a visually hidden one is added. If it already has one, nothing changes. Check that the existing `<h1>` names the page. |
| 7 | Business schema complete | Organization/LocalBusiness gets `address`, `telephone` and `email` from the filter. Empty values are left out. |
| 8 | sameAs | `sameAs` links from `xpb_ar_business`. |
| 9 | llms.txt well-formed | Served by the plugin with a `# ` title, `> ` summary and linked sections (after step 3 above). |
| 10 | Markdown for agents | Homepage with `Accept: text/markdown` returns `text/markdown`. Responses send `Vary: Accept`. |

Also: `/sitemap.xml` lists pages, posts and products with `lastmod`.

## Limits

- The product tools need WooCommerce. Without it, `search_products` and `list_product_categories` return empty results.
- The WebMCP tools exist only in browsers that implement `navigator.modelContext`. The MCP endpoint does not depend on that.
- The server card follows the layout described in the finding (SEP-1649). Check the field names against the published schema.
- This plugin was written without access to pixelboutique.ci. Its platform, theme, existing `<h1>` and Yoast use have not been checked, so run the verify commands below after install.

## Verify after install

```bash
curl -sI https://pixelboutique.ci/llms.txt | head -5
curl -s https://pixelboutique.ci/llms.txt | head -3
curl -s https://pixelboutique.ci/.well-known/mcp/server-card.json | head -20
curl -s -X POST https://pixelboutique.ci/wp-json/pixelboutique-agent/v1/mcp -H 'Content-Type: application/json' -d '{"jsonrpc":"2.0","id":1,"method":"tools/list"}'
curl -s https://pixelboutique.ci/sitemap.xml | head -8
curl -s https://pixelboutique.ci/robots.txt
curl -s -H 'Accept: text/markdown' https://pixelboutique.ci/ | head -5
curl -sI https://pixelboutique.ci/about | grep -i location
```
