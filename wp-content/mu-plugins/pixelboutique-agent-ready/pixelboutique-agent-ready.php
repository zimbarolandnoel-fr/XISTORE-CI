<?php
/**
 * Plugin Name: Pixel Boutique - Agent readiness
 * Description: Makes pixelboutique.ci usable by AI agents: WebMCP tools, an MCP endpoint and server card, a URL sitemap with lastmod, llms.txt, Markdown for Accept: text/markdown, Content-Signal in robots.txt, a single homepage h1, legal links, and Organization/LocalBusiness contact details and sameAs links.
 * Version: 1.0.0
 * Author: Pixel Boutique
 */

if (!defined('ABSPATH')) {
    exit;
}

const XPB_AR_VERSION  = '1.0.0';
const XPB_AR_PROTOCOL = '2025-06-18';
const XPB_AR_SIGNAL   = 'search=yes, ai-train=no';

/* ------------------------------------------------------------------ *
 * Business facts. Nothing is invented: every field starts empty and is
 * only published once it is filled in, either below or through the
 * 'xpb_ar_business' filter (for example from wp-config.php or a
 * site-specific plugin). Empty fields are left out of the output.
 * ------------------------------------------------------------------ */

function xpb_ar_business_defaults(): array
{
    return [
        'name'        => get_bloginfo('name') ?: 'Pixel Boutique',
        'description' => '',
        'address'     => [
            'streetAddress'   => '',
            'addressLocality' => '',
            'addressRegion'   => '',
            'addressCountry'  => '',
        ],
        'telephone' => '',
        'email'     => '',
        'hours'     => '',
        'currency'  => '',
        'sameAs'    => [], // e.g. Facebook, Instagram, TikTok, Google Business Profile URLs
    ];
}

function xpb_ar_business(): array
{
    $business = apply_filters('xpb_ar_business', xpb_ar_business_defaults());
    return is_array($business) ? $business : xpb_ar_business_defaults();
}

/** Keeps only the non-empty address parts. */
function xpb_ar_address(array $business): array
{
    return array_filter($business['address'] ?? [], static fn($v) => is_string($v) && $v !== '');
}

/* ------------------------------------------------------------------ *
 * Page paths. Set these through the 'xpb_ar_paths' filter when the
 * site's slugs differ from the defaults.
 * ------------------------------------------------------------------ */

function xpb_ar_paths(): array
{
    $paths = [
        'about'   => '/about/',
        'terms'   => '/terms/',
        'contact' => '/contact/',
        'shop'    => '/shop/',
    ];
    $filtered = apply_filters('xpb_ar_paths', $paths);
    return is_array($filtered) ? array_merge($paths, $filtered) : $paths;
}

function xpb_ar_path(string $path): string
{
    return rtrim((string) wp_parse_url(home_url($path), PHP_URL_PATH), '/');
}

function xpb_ar_endpoint(): string
{
    return rest_url('pixelboutique-agent/v1/mcp');
}

/* ------------------------------------------------------------------ *
 * Tools (shared by WebMCP in the browser and the MCP endpoint).
 * Read-only. Product tools need WooCommerce and return empty results
 * on a site without it.
 * ------------------------------------------------------------------ */

function xpb_ar_tool_definitions(): array
{
    return [
        [
            'name'        => 'search_products',
            'description' => 'Search the Pixel Boutique catalogue by keyword. Returns product name, page URL, price and stock status.',
            'inputSchema' => [
                'type'       => 'object',
                'properties' => [
                    'query' => ['type' => 'string', 'description' => 'Keywords to search for.'],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 20, 'default' => 10],
                ],
                'required'             => ['query'],
                'additionalProperties' => false,
            ],
        ],
        [
            'name'        => 'list_product_categories',
            'description' => 'List the product categories of Pixel Boutique that currently have products, with their URL and product count.',
            'inputSchema' => ['type' => 'object', 'properties' => new stdClass(), 'additionalProperties' => false],
        ],
        [
            'name'        => 'get_store_info',
            'description' => 'Business name, description, address, phone, email, opening hours and currency of Pixel Boutique.',
            'inputSchema' => ['type' => 'object', 'properties' => new stdClass(), 'additionalProperties' => false],
        ],
    ];
}

function xpb_ar_search_products(string $query, int $limit): array
{
    $query = trim(wp_strip_all_tags($query));
    if ($query === '') {
        return ['error' => 'The query parameter is required.'];
    }
    $limit = max(1, min(20, $limit));

    $found = new WP_Query([
        'post_type'      => 'product',
        'post_status'    => 'publish',
        's'              => $query,
        'posts_per_page' => $limit,
        'no_found_rows'  => true,
    ]);

    $products = [];
    foreach ($found->posts as $post) {
        $product = function_exists('wc_get_product') ? wc_get_product($post->ID) : null;
        $price   = $product ? $product->get_price() : '';
        $products[] = [
            'name'     => get_the_title($post),
            'url'      => get_permalink($post),
            'price'    => $price !== '' ? (float) $price : null,
            'in_stock' => $product ? $product->is_in_stock() : null,
        ];
    }

    return ['query' => $query, 'count' => count($products), 'products' => $products];
}

function xpb_ar_list_categories(): array
{
    if (!taxonomy_exists('product_cat')) {
        return ['categories' => []];
    }
    $terms = get_terms(['taxonomy' => 'product_cat', 'hide_empty' => true]);
    if (is_wp_error($terms)) {
        return ['categories' => []];
    }

    $categories = [];
    foreach ($terms as $term) {
        $url = get_term_link($term);
        if (is_wp_error($url)) {
            continue;
        }
        $categories[] = ['name' => $term->name, 'url' => $url, 'product_count' => (int) $term->count];
    }

    return ['categories' => $categories];
}

function xpb_ar_call_tool(string $name, array $args): ?array
{
    switch ($name) {
        case 'search_products':
            return xpb_ar_search_products((string) ($args['query'] ?? ''), (int) ($args['limit'] ?? 10));
        case 'list_product_categories':
            return xpb_ar_list_categories();
        case 'get_store_info':
            $b = xpb_ar_business();
            return array_merge($b, ['address' => xpb_ar_address($b)]);
    }
    return null;
}

/* ------------------------------------------------------------------ *
 * MCP endpoint (JSON-RPC 2.0, Streamable HTTP, JSON responses only).
 * ------------------------------------------------------------------ */

function xpb_ar_rpc_result($id, $result): array
{
    return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
}

function xpb_ar_rpc_error($id, int $code, string $message): array
{
    return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
}

/**
 * Handles one JSON-RPC message. Returns null for notifications (no reply).
 */
function xpb_ar_mcp_dispatch($request): ?array
{
    if (!is_array($request) || ($request['jsonrpc'] ?? '') !== '2.0' || !isset($request['method']) || !is_string($request['method'])) {
        return xpb_ar_rpc_error(null, -32600, 'Invalid Request');
    }
    if (!array_key_exists('id', $request)) {
        return null; // notification, e.g. notifications/initialized
    }

    $id     = $request['id'];
    $method = $request['method'];
    $params = is_array($request['params'] ?? null) ? $request['params'] : [];

    switch ($method) {
        case 'initialize':
            return xpb_ar_rpc_result($id, [
                'protocolVersion' => XPB_AR_PROTOCOL,
                'capabilities'    => ['tools' => ['listChanged' => false]],
                'serverInfo'      => ['name' => 'pixelboutique-store', 'version' => XPB_AR_VERSION],
                'instructions'    => 'Read-only tools for the Pixel Boutique catalogue and store information.',
            ]);

        case 'ping':
            return xpb_ar_rpc_result($id, new stdClass());

        case 'tools/list':
            return xpb_ar_rpc_result($id, ['tools' => xpb_ar_tool_definitions()]);

        case 'tools/call':
            $name  = (string) ($params['name'] ?? '');
            $names = array_column(xpb_ar_tool_definitions(), 'name');
            if (!in_array($name, $names, true)) {
                return xpb_ar_rpc_error($id, -32602, 'Unknown tool: ' . $name);
            }
            $args = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];
            $data = xpb_ar_call_tool($name, $args);
            return xpb_ar_rpc_result($id, [
                'content' => [['type' => 'text', 'text' => wp_json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]],
                'isError' => false,
            ]);
    }

    return xpb_ar_rpc_error($id, -32601, 'Method not found: ' . $method);
}

add_action('rest_api_init', static function () {
    register_rest_route('pixelboutique-agent/v1', '/mcp', [
        'methods'             => 'POST',
        'permission_callback' => '__return_true',
        'callback'            => static function (WP_REST_Request $request) {
            $body = json_decode($request->get_body(), true);

            if (is_array($body) && array_is_list($body)) {
                $replies = array_values(array_filter(array_map('xpb_ar_mcp_dispatch', $body)));
                return $replies ? new WP_REST_Response($replies) : new WP_REST_Response(null, 202);
            }

            $reply = xpb_ar_mcp_dispatch($body);
            return $reply ? new WP_REST_Response($reply) : new WP_REST_Response(null, 202);
        },
    ]);
});

/* ------------------------------------------------------------------ *
 * Raw routes served before WordPress redirects them: sitemap, llms.txt,
 * server card, and English aliases for the legal pages.
 * ------------------------------------------------------------------ */

function xpb_ar_server_card(): array
{
    return [
        'name'         => 'pixelboutique-store',
        'title'        => 'Pixel Boutique store',
        'version'      => XPB_AR_VERSION,
        'description'  => 'Read-only MCP tools for Pixel Boutique: catalogue search, categories and store information.',
        'homepage'     => home_url('/'),
        'endpoint'     => ['url' => xpb_ar_endpoint(), 'transport' => 'streamable-http'],
        'capabilities' => ['tools' => ['listChanged' => false]],
        'tools'        => array_map(static function ($tool) {
            return ['name' => $tool['name'], 'description' => $tool['description']];
        }, xpb_ar_tool_definitions()),
        'authentication' => ['required' => false],
    ];
}

function xpb_ar_markdown(): string
{
    $b     = xpb_ar_business();
    $p     = xpb_ar_paths();
    $home  = home_url('/');
    $addr  = xpb_ar_address($b);

    $md  = "# {$b['name']}\n\n";
    if ($b['description'] !== '') {
        $md .= "> {$b['description']}\n\n";
    }
    $md .= "## Boutique\n";
    $md .= "- [Accueil]({$home}): page d'accueil\n";
    $md .= '- [Boutique](' . home_url($p['shop']) . "): tous les produits\n";

    $categories = taxonomy_exists('product_cat') ? get_terms(['taxonomy' => 'product_cat', 'hide_empty' => true]) : [];
    if (!is_wp_error($categories) && $categories) {
        $md .= "\n## Catégories\n";
        foreach ($categories as $term) {
            $url = get_term_link($term);
            if (!is_wp_error($url)) {
                $md .= "- [{$term->name}]({$url}): {$term->count} produit(s)\n";
            }
        }
    }

    $md .= "\n## Informations\n";
    $md .= '- [À propos](' . home_url($p['about']) . "): la boutique\n";
    $md .= '- [Contact](' . home_url($p['contact']) . "): nous joindre\n";
    $md .= '- [Conditions](' . home_url($p['terms']) . "): conditions d'utilisation et de vente\n";

    $md .= "\n## Agents\n";
    $md .= '- [MCP endpoint](' . xpb_ar_endpoint() . "): tools search_products, list_product_categories, get_store_info\n";
    $md .= '- [MCP server card](' . home_url('/.well-known/mcp/server-card.json') . ")\n";
    $md .= '- [Sitemap](' . home_url('/sitemap.xml') . ")\n";

    $contact = [];
    if ($addr) {
        $contact[] = '- Adresse : ' . implode(', ', $addr);
    }
    if ($b['telephone'] !== '') {
        $contact[] = "- Téléphone : {$b['telephone']}";
    }
    if ($b['email'] !== '') {
        $contact[] = "- E-mail : {$b['email']}";
    }
    if ($b['hours'] !== '') {
        $contact[] = "- Horaires : {$b['hours']}";
    }
    if ($contact) {
        $md .= "\n## Coordonnées\n" . implode("\n", $contact) . "\n";
    }

    return $md;
}

function xpb_ar_send_sitemap(): void
{
    $posts = get_posts([
        'post_type'              => ['page', 'post', 'product'],
        'post_status'            => 'publish',
        'posts_per_page'         => 5000,
        'orderby'                => 'modified',
        'order'                  => 'DESC',
        'no_found_rows'          => true,
        'update_post_meta_cache' => false,
        'update_post_term_cache' => false,
    ]);

    $entries = [[home_url('/'), $posts ? $posts[0]->post_modified_gmt : null]];
    foreach ($posts as $post) {
        $url = get_permalink($post);
        if ($url && $url !== home_url('/')) {
            $entries[] = [$url, $post->post_modified_gmt];
        }
    }

    header('Content-Type: application/xml; charset=UTF-8');
    echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
    foreach ($entries as [$url, $modified]) {
        $lastmod = $modified ? gmdate('Y-m-d\TH:i:s\Z', strtotime($modified . ' UTC')) : gmdate('Y-m-d\TH:i:s\Z');
        echo "\t<url>\n\t\t<loc>" . esc_url($url) . "</loc>\n\t\t<lastmod>{$lastmod}</lastmod>\n\t</url>\n";
    }
    echo "</urlset>\n";
    exit;
}

add_action('init', static function () {
    $path = rtrim((string) wp_parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH), '/');
    $p    = xpb_ar_paths();

    // English aliases for the legal pages, so keyword checks find them.
    $aliases = [
        xpb_ar_path('/about') => $p['about'],
        xpb_ar_path('/terms') => $p['terms'],
    ];
    if (isset($aliases[$path]) && rtrim($aliases[$path], '/') !== $path) {
        header('Location: ' . home_url($aliases[$path]), true, 301);
        exit;
    }

    if ($path === xpb_ar_path('/sitemap.xml')) {
        xpb_ar_send_sitemap();
    }

    if ($path === xpb_ar_path('/llms.txt')) {
        header('Content-Type: text/plain; charset=UTF-8');
        echo xpb_ar_markdown();
        exit;
    }

    if ($path === xpb_ar_path('/.well-known/mcp/server-card.json')) {
        header('Content-Type: application/json; charset=UTF-8');
        header('Cache-Control: public, max-age=3600');
        echo wp_json_encode(xpb_ar_server_card(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        exit;
    }
}, 0);

/* ------------------------------------------------------------------ *
 * Markdown for agents, and one h1 on the homepage.
 * ------------------------------------------------------------------ */

add_action('template_redirect', static function () {
    header('Vary: Accept', false);

    if (!is_front_page()) {
        return;
    }

    $accept = $_SERVER['HTTP_ACCEPT'] ?? '';
    if (stripos($accept, 'text/markdown') !== false) {
        header('Content-Type: text/markdown; charset=UTF-8');
        header('Vary: Accept', false);
        echo xpb_ar_markdown();
        exit;
    }

    // Item 6: exactly one h1. If the theme already has one, leave it alone.
    // If it has none, add a visually hidden one that names the page.
    ob_start(static function (string $html): string {
        if (preg_match_all('#<h1[\s>]#i', $html) !== 0) {
            return $html;
        }
        $h1 = '<h1 class="screen-reader-text">' . esc_html(xpb_ar_business()['name'] . ' : boutique en ligne') . '</h1>';
        return preg_replace('#<body[^>]*>#i', '$0' . $h1, $html, 1) ?? $html;
    });
}, 1);

/* ------------------------------------------------------------------ *
 * robots.txt: Content-Signal directive (contentsignals.org).
 * ------------------------------------------------------------------ */

add_filter('robots_txt', static function (string $output): string {
    if (strpos($output, 'Content-Signal:') !== false) {
        return $output;
    }
    return preg_replace(
        '/^User-agent: \*\R/m',
        '${0}Content-Signal: ' . XPB_AR_SIGNAL . "\n",
        $output,
        1
    ) ?? $output;
});

/* ------------------------------------------------------------------ *
 * Yoast schema: contact details, address and sameAs on the Organization
 * and LocalBusiness nodes. Only non-empty values are added.
 * ------------------------------------------------------------------ */

add_filter('wpseo_schema_graph', static function ($graph) {
    if (!is_array($graph)) {
        return $graph;
    }
    $b    = xpb_ar_business();
    $addr = xpb_ar_address($b);

    foreach ($graph as &$node) {
        if (!is_array($node)) {
            continue;
        }
        $types = (array) ($node['@type'] ?? []);
        if (!array_intersect($types, ['Organization', 'LocalBusiness', 'Store', 'OnlineStore'])) {
            continue;
        }
        if ($addr && empty($node['address'])) {
            $node['address'] = ['@type' => 'PostalAddress'] + $addr;
        }
        if ($b['telephone'] !== '' && empty($node['telephone'])) {
            $node['telephone'] = $b['telephone'];
        }
        if ($b['email'] !== '' && empty($node['email'])) {
            $node['email'] = $b['email'];
        }
        if ($b['sameAs'] && empty($node['sameAs'])) {
            $node['sameAs'] = array_values($b['sameAs']);
        }
    }
    unset($node);
    return $graph;
});

/* ------------------------------------------------------------------ *
 * Homepage footer: links to the about and terms pages.
 * ------------------------------------------------------------------ */

add_action('wp_footer', static function () {
    if (!is_front_page()) {
        return;
    }
    $p = xpb_ar_paths();
    echo '<nav class="xpb-ar-legal" aria-label="Informations" style="text-align:center;padding:12px 16px;font-size:14px">'
        . '<a href="' . esc_url(home_url($p['about'])) . '">À propos</a> · '
        . '<a href="' . esc_url(home_url($p['terms'])) . '">Conditions</a>'
        . '</nav>';
}, 99);

/* ------------------------------------------------------------------ *
 * WebMCP: register the tools with the browser on page load.
 * ------------------------------------------------------------------ */

add_action('wp_footer', static function () {
    $config = [
        'endpoint' => xpb_ar_endpoint(),
        'tools'    => xpb_ar_tool_definitions(),
    ];
    ?>
    <script id="xpb-webmcp">
    (function () {
        var cfg = <?php echo wp_json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); ?>;
        var mc = navigator.modelContext;
        if (!mc || typeof mc.registerTool !== 'function') {
            return;
        }

        function callTool(name, args) {
            return fetch(cfg.endpoint, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                body: JSON.stringify({
                    jsonrpc: '2.0',
                    id: Date.now(),
                    method: 'tools/call',
                    params: { name: name, arguments: args || {} }
                })
            }).then(function (r) { return r.json(); }).then(function (j) {
                if (j.error) { throw new Error(j.error.message); }
                return j.result;
            });
        }

        cfg.tools.forEach(function (t) {
            try {
                mc.registerTool({
                    name: t.name,
                    description: t.description,
                    inputSchema: t.inputSchema,
                    execute: function (input) { return callTool(t.name, input); }
                });
            } catch (e) {
                console.warn('WebMCP: could not register ' + t.name, e);
            }
        });
    })();
    </script>
    <?php
}, 100);
