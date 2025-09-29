<?php

/**
 * Fetches all products from the Shopify store, handling pagination and caching.
 * @return array An array of product data or an array with error details on failure.
 */
function fetchShopifyProducts() {
    $access_token = getenv('SHOPIFY_ACCESS_TOKEN');
    $shop_url = getenv('SHOPIFY_SHOP_URL') ?: 'uratex-philippines.myshopify.com';
    $api_version = getenv('SHOPIFY_API_VERSION') ?: '2025-07';

    if (empty($access_token)) {
        error_log('Shopify access token not set.');
        return ['error' => 'Configuration error', 'details' => 'Shopify access token not set.'];
    }

    $shop_endpoint = "https://{$shop_url}/admin/api/{$api_version}/graphql.json";
    $cache_file = 'products_cache.json';
    $cache_expiry = 3600; // 1 hour in seconds

    // Check cache
    if (file_exists($cache_file) && (time() - filemtime($cache_file)) < $cache_expiry) {
        $fp = fopen($cache_file, 'r');
        if (flock($fp, LOCK_SH)) {
            $all_products = json_decode(file_get_contents($cache_file), true);
            flock($fp, LOCK_UN);
            fclose($fp);
            return $all_products ?: [];
        }
        fclose($fp);
    }

    // Fetch shop currency
    $shop_query = '{ shop { currencyCode } }';
    $shop_payload = json_encode(['query' => $shop_query]);

    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $shop_endpoint);
    curl_setopt($ch, CURLOPT_POST, 1);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $shop_payload);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Content-Type: application/json',
        "X-Shopify-Access-Token: {$access_token}"
    ]);
    $shop_response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

    if ($shop_response === false) {
        error_log("Shopify GraphQL error for shop: " . curl_error($ch));
        $currency = 'PHP'; // Fallback
    } elseif ($httpCode !== 200) {
        error_log("Shopify GraphQL error for shop: HTTP $httpCode");
        $currency = 'PHP';
    } else {
        $shop_data = json_decode($shop_response, true);
        $currency = $shop_data['data']['shop']['currencyCode'] ?? 'PHP';
    }
    curl_close($ch);

    // Fetch products with pagination
    $all_products = [];
    $has_next_page = true;
    $end_cursor = null;
    $maxRetries = 3;
    $retryDelay = 2; // seconds

    while ($has_next_page) {
        $products_query = '{ products(first: 250' . ($end_cursor ? ', after: "' . $end_cursor . '"' : '') . ') { edges { node { title description tags variants(first: 1) { edges { node { price } } } } } pageInfo { hasNextPage endCursor } } }';
        $products_payload = json_encode(['query' => $products_query]);

        $attempt = 0;
        do {
            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, $shop_endpoint);
            curl_setopt($ch, CURLOPT_POST, 1);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $products_payload);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
            curl_setopt($ch, CURLOPT_HTTPHEADER, [
                'Content-Type: application/json',
                "X-Shopify-Access-Token: {$access_token}"
            ]);
            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

            if ($response === false) {
                error_log("Shopify GraphQL error for products: " . curl_error($ch));
                curl_close($ch);
                return ['error' => 'Failed to fetch products', 'details' => curl_error($ch)];
            } elseif ($httpCode === 429) {
                error_log("Shopify rate limit exceeded. Attempt " . ($attempt + 1));
                sleep($retryDelay * ($attempt + 1));
                curl_close($ch);
                $attempt++;
                continue;
            } elseif ($httpCode !== 200) {
                error_log("Shopify GraphQL error for products: HTTP $httpCode");
                curl_close($ch);
                return ['error' => 'Failed to fetch products', 'details' => "HTTP $httpCode"];
            }
            curl_close($ch);

            $products_data = json_decode($response, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                error_log("JSON decode error: " . json_last_error_msg());
                return ['error' => 'Invalid response format', 'details' => json_last_error_msg()];
            }

            if (isset($products_data['data']['products']['edges'])) {
                foreach ($products_data['data']['products']['edges'] as $edge) {
                    $product = $edge['node'];
                    $price = $product['variants']['edges'][0]['node']['price'] ?? null;
                    $all_products[] = [
                        'title' => $product['title'],
                        'price' => $price,
                        'currency' => $currency,
                        'description' => $product['description'] ?? '',
                        'tags' => $product['tags'] ?? []
                    ];
                }
            }

            $page_info = $products_data['data']['products']['pageInfo'] ?? [];
            $has_next_page = $page_info['hasNextPage'] ?? false;
            $end_cursor = $page_info['endCursor'] ?? null;
            break;
        } while ($attempt < $maxRetries);

        if ($attempt >= $maxRetries) {
            error_log("Shopify rate limit exceeded after $maxRetries attempts.");
            return ['error' => 'Rate limit exceeded', 'details' => 'Unable to fetch products after multiple attempts.'];
        }
    }

    // Save to cache with file locking
    if (is_writable(dirname($cache_file))) {
        $fp = fopen($cache_file, 'c');
        if (flock($fp, LOCK_EX)) {
            file_put_contents($cache_file, json_encode($all_products));
            flock($fp, LOCK_UN);
        }
        fclose($fp);
    } else {
        error_log('Cannot write to cache file: ' . $cache_file);
    }

    return $all_products;
}
?>