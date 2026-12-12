<?php
/**
 * Plugin Name: Xiaomi Abidjan - Agent readiness
 * Description: Makes xiaomiabidjan.ci usable by AI agents: WebMCP tools, an MCP endpoint and server card, a URL sitemap with lastmod, llms.txt, Markdown for Accept: text/markdown, Content-Signal in robots.txt, a visible homepage heading and legal links, an Organization address, and Offer prices (XOF) in the homepage JSON-LD.
 * Version: 1.0.0
 * Author: Xiaomi Abidjan
 */

if (!defined('ABSPATH')) {
    exit;
}

const XACI_AR_VERSION  = '1.0.0';
const XACI_AR_PROTOCOL = '2025-06-18';
const XACI_AR_SIGNAL   = 'search=yes, ai-train=no';

/* ------------------------------------------------------------------ *
 * Business facts (kept in sync with the LocalBusiness JSON-LD).
 * ------------------------------------------------------------------ */

function xaci_ar_business(): array
{
    return [
        'name'        => 'Xiaomi Abidjan',
        'description' => "Boutique spécialisée dans la vente de smartphones, tablettes, téléviseurs, accessoires et objets connectés Xiaomi à Abidjan, en Côte d'Ivoire.",
        'address'     => [
            'streetAddress'   => 'Gare de Bassam, Centre commercial Koubeissi, 1er étage à droite',
            'addressLocality' => 'Treichville',
            'addressRegion'   => 'Abidjan',
            'addressCountry'  => 'CI',
        ],
        'telephone' => '+2250707523449',
        'email'     => 'support@xiaomiabidjan.ci',
        'hours'     => 'Lundi à samedi, 09:00-18:00',
        'currency'  => 'XOF',
    ];
}

function xaci_ar_path(string $path): string
{
    return rtrim((string) wp_parse_url(home_url($path), PHP_URL_PATH), '/');
}

function xaci_ar_endpoint(): string
{
    return rest_url('xiaomi-agent/v1/mcp');
}

/* ------------------------------------------------------------------ *
 * Tools (shared by WebMCP in the browser and the MCP endpoint).
 * ------------------------------------------------------------------ */

function xaci_ar_tool_definitions(): array
{
    return [
        [
            'name'        => 'search_products',
            'description' => 'Search the Xiaomi Abidjan catalogue by keyword. Returns product name, page URL, price in XOF and stock status.',
            'inputSchema' => [
                'type'       => 'object',
                'properties' => [
                    'query' => ['type' => 'string', 'description' => 'Keywords, for example "Redmi Note 17" or "montre".'],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 20, 'default' => 10],
                ],
                'required'             => ['query'],
                'additionalProperties' => false,
            ],
        ],
        [
            'name'        => 'list_product_categories',
            'description' => 'List the product categories of Xiaomi Abidjan that currently have products, with their URL and product count.',
            'inputSchema' => ['type' => 'object', 'properties' => new stdClass(), 'additionalProperties' => false],
        ],
        [
            'name'        => 'get_store_info',
            'description' => 'Business name, address, phone, email, opening hours and currency of Xiaomi Abidjan.',
            'inputSchema' => ['type' => 'object', 'properties' => new stdClass(), 'additionalProperties' => false],
        ],
    ];
}

function xaci_ar_search_products(string $query, int $limit): array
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
            'name'      => get_the_title($post),
            'url'       => get_permalink($post),
            'price_xof' => $price !== '' ? (float) $price : null,
            'in_stock'  => $product ? $product->is_in_stock() : null,
        ];
    }

    return ['query' => $query, 'count' => count($products), 'products' => $products];
}

function xaci_ar_list_categories(): array
{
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

function xaci_ar_call_tool(string $name, array $args): ?array
{
    switch ($name) {
        case 'search_products':
            return xaci_ar_search_products((string) ($args['query'] ?? ''), (int) ($args['limit'] ?? 10));
        case 'list_product_categories':
            return xaci_ar_list_categories();
        case 'get_store_info':
            return xaci_ar_business();
    }
    return null;
}

/* ------------------------------------------------------------------ *
 * MCP endpoint (JSON-RPC 2.0, Streamable HTTP, JSON responses only).
 * ------------------------------------------------------------------ */

function xaci_ar_rpc_result($id, $result): array
{
    return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
}

function xaci_ar_rpc_error($id, int $code, string $message): array
{
    return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
}

/**
 * Handles one JSON-RPC message. Returns null for notifications (no reply).
 */
function xaci_ar_mcp_dispatch($request): ?array
{
    if (!is_array($request) || ($request['jsonrpc'] ?? '') !== '2.0' || !isset($request['method']) || !is_string($request['method'])) {
        return xaci_ar_rpc_error(null, -32600, 'Invalid Request');
    }
    if (!array_key_exists('id', $request)) {
        return null; // notification, e.g. notifications/initialized
    }

    $id     = $request['id'];
    $method = $request['method'];
    $params = is_array($request['params'] ?? null) ? $request['params'] : [];

    switch ($method) {
        case 'initialize':
            return xaci_ar_rpc_result($id, [
                'protocolVersion' => XACI_AR_PROTOCOL,
                'capabilities'    => ['tools' => ['listChanged' => false]],
                'serverInfo'      => ['name' => 'xiaomi-abidjan-store', 'version' => XACI_AR_VERSION],
                'instructions'    => 'Read-only tools for the Xiaomi Abidjan catalogue and store information.',
            ]);

        case 'ping':
            return xaci_ar_rpc_result($id, new stdClass());

        case 'tools/list':
            return xaci_ar_rpc_result($id, ['tools' => xaci_ar_tool_definitions()]);

        case 'tools/call':
            $name  = (string) ($params['name'] ?? '');
            $names = array_column(xaci_ar_tool_definitions(), 'name');
            if (!in_array($name, $names, true)) {
                return xaci_ar_rpc_error($id, -32602, 'Unknown tool: ' . $name);
            }
            $args = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];
            $data = xaci_ar_call_tool($name, $args);
            return xaci_ar_rpc_result($id, [
                'content' => [['type' => 'text', 'text' => wp_json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]],
                'isError' => false,
            ]);
    }

    return xaci_ar_rpc_error($id, -32601, 'Method not found: ' . $method);
}

add_action('rest_api_init', static function () {
    register_rest_route('xiaomi-agent/v1', '/mcp', [
        'methods'             => 'POST',
        'permission_callback' => '__return_true',
        'callback'            => static function (WP_REST_Request $request) {
            $body = json_decode($request->get_body(), true);

            if (is_array($body) && array_is_list($body)) {
                $replies = array_values(array_filter(array_map('xaci_ar_mcp_dispatch', $body)));
                return $replies ? new WP_REST_Response($replies) : new WP_REST_Response(null, 202);
            }

            $reply = xaci_ar_mcp_dispatch($body);
            return $reply ? new WP_REST_Response($reply) : new WP_REST_Response(null, 202);
        },
    ]);
});

/* ------------------------------------------------------------------ *
 * Raw routes served before WordPress redirects them: sitemap, llms.txt,
 * server card, and English aliases for the legal pages.
 * ------------------------------------------------------------------ */

function xaci_ar_server_card(): array
{
    return [
        'name'         => 'xiaomi-abidjan-store',
        'title'        => 'Xiaomi Abidjan store',
        'version'      => XACI_AR_VERSION,
        'description'  => 'Read-only MCP tools for the official Xiaomi store in Abidjan: catalogue search, categories and store information.',
        'homepage'     => home_url('/'),
        'endpoint'     => ['url' => xaci_ar_endpoint(), 'transport' => 'streamable-http'],
        'capabilities' => ['tools' => ['listChanged' => false]],
        'tools'        => array_map(static function ($tool) {
            return ['name' => $tool['name'], 'description' => $tool['description']];
        }, xaci_ar_tool_definitions()),
        'authentication' => ['required' => false],
    ];
}

function xaci_ar_markdown(): string
{
    $b    = xaci_ar_business();
    $home = home_url('/');

    $md  = "# {$b['name']}\n\n";
    $md .= "> {$b['description']}\n\n";
    $md .= "## Boutique\n";
    $md .= "- [Accueil]({$home}): catalogue officiel Xiaomi\n";
    $md .= '- [Boutique](' . home_url('/boutique/') . "): tous les produits\n";
    $md .= '- [Promotions](' . home_url('/promotions/') . "): offres en cours\n";
    $md .= '- [Comparer](' . home_url('/compare/') . "): comparer des produits\n";

    $categories = get_terms(['taxonomy' => 'product_cat', 'hide_empty' => true]);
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
    $md .= '- [À propos](' . home_url('/a-propos/') . "): la boutique\n";
    $md .= '- [Contact](' . home_url('/contact/') . "): nous joindre\n";
    $md .= '- [Service après-vente](' . home_url('/service-apres-vente/') . "): assistance\n";
    $md .= '- [Retours et remboursements](' . home_url('/retours-et-remboursements/') . "): politique de retour\n";
    $md .= '- [Conditions générales de vente](' . home_url('/conditions-generales-de-vente/') . "): conditions d'achat\n";
    $md .= '- [Politique de confidentialité](' . home_url('/politique-de-confidentialite/') . "): données personnelles\n";

    $md .= "\n## Agents\n";
    $md .= '- [MCP endpoint](' . xaci_ar_endpoint() . "): tools search_products, list_product_categories, get_store_info\n";
    $md .= '- [MCP server card](' . home_url('/.well-known/mcp/server-card.json') . ")\n";
    $md .= '- [Sitemap](' . home_url('/sitemap.xml') . ")\n";

    $md .= "\n## Coordonnées\n";
    $md .= "- Adresse : {$b['address']['streetAddress']}, {$b['address']['addressLocality']}, {$b['address']['addressRegion']}, Côte d'Ivoire\n";
    $md .= "- Téléphone : {$b['telephone']}\n";
    $md .= "- E-mail : {$b['email']}\n";
    $md .= "- Horaires : {$b['hours']}\n";

    return $md;
}

function xaci_ar_send_sitemap(): void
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

    $aliases = [
        xaci_ar_path('/about') => '/a-propos/',
        xaci_ar_path('/terms') => '/conditions-generales-de-vente/',
    ];
    if (isset($aliases[$path])) {
        header('Location: ' . home_url($aliases[$path]), true, 301);
        exit;
    }

    if ($path === xaci_ar_path('/sitemap.xml')) {
        xaci_ar_send_sitemap();
    }

    if ($path === xaci_ar_path('/llms.txt')) {
        header('Content-Type: text/plain; charset=UTF-8');
        echo xaci_ar_markdown();
        exit;
    }

    if ($path === xaci_ar_path('/.well-known/mcp/server-card.json')) {
        header('Content-Type: application/json; charset=UTF-8');
        header('Cache-Control: public, max-age=3600');
        echo wp_json_encode(xaci_ar_server_card(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        exit;
    }
}, 0);

/* ------------------------------------------------------------------ *
 * Markdown for agents and a descriptive homepage heading.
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
        echo xaci_ar_markdown();
        exit;
    }

    // Item 7: the homepage has one h1 that says what the page is about.
    ob_start(static function (string $html): string {
        return preg_replace(
            '#<h1 class="screen-reader-text">[^<]*</h1>#',
            '<h1 class="screen-reader-text">Boutique Xiaomi officielle à Abidjan</h1>',
            $html,
            1
        ) ?? $html;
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
        '${0}Content-Signal: ' . XACI_AR_SIGNAL . "\n",
        $output,
        1
    ) ?? $output;
});

/* ------------------------------------------------------------------ *
 * Yoast schema: add address and contact details to the Organization node.
 * ------------------------------------------------------------------ */

add_filter('wpseo_schema_graph', static function ($graph) {
    if (!is_array($graph)) {
        return $graph;
    }
    $business = xaci_ar_business();
    foreach ($graph as &$node) {
        if (!is_array($node) || !in_array('Organization', (array) ($node['@type'] ?? []), true)) {
            continue;
        }
        if (empty($node['address'])) {
            $node['address'] = ['@type' => 'PostalAddress'] + $business['address'];
        }
        $node['telephone'] = $node['telephone'] ?? $business['telephone'];
        $node['email']     = $node['email'] ?? $business['email'];
    }
    unset($node);
    return $graph;
});

/* ------------------------------------------------------------------ *
 * Prices in structured data: the homepage lists featured products as
 * an ItemList, each Product with an Offer that has price and currency.
 * Prices are already in the HTML; this makes them machine-readable from
 * the homepage's own JSON-LD, without needing a product page visit.
 * ------------------------------------------------------------------ */

const XACI_AR_FEATURED_CACHE = 'xaci_ar_featured_offers';

function xaci_ar_featured_offers(): array
{
    $cached = get_transient(XACI_AR_FEATURED_CACHE);
    if (is_array($cached)) {
        return $cached;
    }

    $items = [];
    if (function_exists('wc_get_products')) {
        $products = wc_get_products([
            'status'  => 'publish',
            'limit'   => 12,
            'orderby' => 'menu_order',
            'order'   => 'ASC',
        ]);
        foreach ($products as $product) {
            $price = $product->get_price();
            if ($price === '' || (float) $price <= 0) {
                continue;
            }
            $items[] = [
                '@type'    => 'ListItem',
                'position' => count($items) + 1,
                'item'     => [
                    '@type'  => 'Product',
                    'name'   => $product->get_name(),
                    'url'    => get_permalink($product->get_id()),
                    'offers' => [
                        '@type'         => 'Offer',
                        'price'         => (float) $price,
                        'priceCurrency' => xaci_ar_business()['currency'],
                        'availability'  => $product->is_in_stock()
                            ? 'https://schema.org/InStock'
                            : 'https://schema.org/OutOfStock',
                        'url'           => get_permalink($product->get_id()),
                        'seller'        => ['@type' => 'Organization', 'name' => xaci_ar_business()['name']],
                    ],
                ],
            ];
        }
    }

    set_transient(XACI_AR_FEATURED_CACHE, $items, HOUR_IN_SECONDS);
    return $items;
}

add_filter('wpseo_schema_graph', static function ($graph) {
    if (!is_array($graph) || !is_front_page()) {
        return $graph;
    }
    $items = xaci_ar_featured_offers();
    if ($items) {
        $graph[] = [
            '@type'           => 'ItemList',
            '@id'             => home_url('/#featured-products'),
            'name'            => 'Produits Xiaomi à Abidjan (prix en FCFA)',
            'numberOfItems'   => count($items),
            'itemListElement' => $items,
        ];
    }
    return $graph;
}, 20);

add_action('save_post_product', static function () {
    delete_transient(XACI_AR_FEATURED_CACHE);
});

/* ------------------------------------------------------------------ *
 * Homepage links to the about and terms pages.
 * ------------------------------------------------------------------ */

add_action('wp_footer', static function () {
    if (!is_front_page()) {
        return;
    }
    echo '<nav class="xaci-ar-legal" aria-label="Informations" style="text-align:center;padding:12px 16px;font-size:14px">'
        . '<a href="' . esc_url(home_url('/a-propos/')) . '">À propos</a> · '
        . '<a href="' . esc_url(home_url('/conditions-generales-de-vente/')) . '">Conditions générales de vente</a>'
        . '</nav>';
}, 99);

/* ------------------------------------------------------------------ *
 * WebMCP: register the tools with the browser on page load.
 * ------------------------------------------------------------------ */

add_action('wp_footer', static function () {
    $config = [
        'endpoint' => xaci_ar_endpoint(),
        'tools'    => xaci_ar_tool_definitions(),
    ];
    ?>
    <script id="xaci-webmcp">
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
