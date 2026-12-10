<?php
declare(strict_types=1);
require_once __DIR__ . '/sheets.php';

/**
 * Tobacco Product List is the sole new-order catalogue authority. Reuse the existing
 * read/parse CSV transport without changing timesheet SPREADSHEET_ID.
 */
const ORDER_INVENTORY_SPREADSHEET_ID = '14WK0DF8zWMMimq7GNSy_krGG7HuG_yaEXovNBXCbk7Q';
const ORDER_INVENTORY_TTL = 180;
const ORDER_INVENTORY_SHEET_GID = 1550236204; // Inventory tab, verified from Google Sheets metadata.

function order_inventory_csv(): array
{
    $cache = sys_get_temp_dir() . '/merd_alpha_tobacco_product_list_v1_' . sha1(ORDER_INVENTORY_SPREADSHEET_ID) . '.csv';
    $csv = false;
    if (is_file($cache) && (time() - (int)filemtime($cache)) < ORDER_INVENTORY_TTL) {
        $csv = file_get_contents($cache);
    }
    if ($csv === false) {
        // Use the full tab CSV export, not the filtered GViz view.
        $url = 'https://docs.google.com/spreadsheets/d/' . rawurlencode(ORDER_INVENTORY_SPREADSHEET_ID)
            . '/export?format=csv&gid=' . ORDER_INVENTORY_SHEET_GID;
        $csv = fetch_url($url);
        if (stripos($csv, '<html') !== false || strlen($csv) < 500) {
            throw new RuntimeException('Tobacco Product List did not return a valid CSV export.');
        }
        // Validate the complete schema before replacing the cache.
        order_inventory_parse($csv);
        $tmp = $cache . '.' . bin2hex(random_bytes(6));
        if (file_put_contents($tmp, $csv, LOCK_EX) !== false) {
            @rename($tmp, $cache);
        } else {
            @unlink($tmp);
        }
    }
    return order_inventory_parse($csv);
}

function order_inventory_parse(string $csv): array
{
    $parsed = parse_csv_string($csv);
    $required = ['Category','Name','Code_1','Code_2','Code_3',
        'MX_Ceilings','EX_Ceilings','DX_Ceilings','RX_Ceilings'];
    foreach ($required as $column) {
        if (!in_array($column, $parsed['headers'], true)) {
            throw new RuntimeException('Tobacco Product List missing required column: ' . $column);
        }
    }
    $eligible = ['Tobacco'=>0, 'Tobacco Accessories'=>0, 'Lighters'=>0];
    foreach ($parsed['rows'] as $row) {
        $category = trim((string)($row['Category'] ?? ''));
        if (isset($eligible[$category]) && trim((string)($row['Name'] ?? '')) !== '') $eligible[$category]++;
    }
    if (count($parsed['rows']) < 100 || min($eligible) === 0) {
        throw new RuntimeException('Tobacco Product List export is incomplete; refusing order catalogue.');
    }
    return $parsed['rows'];
}

function order_catalog(string $store): array
{
    return order_catalog_from_rows($store, order_inventory_csv());
}

function order_catalog_from_rows(string $store, array $rows): array
{
    $columns = ['MX'=>'MX_Ceilings','ET'=>'EX_Ceilings','DT'=>'DX_Ceilings','RT'=>'RX_Ceilings'];
    if (!isset($columns[$store])) {
        throw new InvalidArgumentException('Unknown store.');
    }
    $products = [];
    foreach ($rows as $row) {
        $category = trim((string)($row['Category'] ?? ''));
        $type = match ($category) {
            'Tobacco' => 'AUTO',
            'Lighters', 'Tobacco Accessories' => 'MANUAL',
            default => null
        };
        if ($type === null) continue;
        $name = trim((string)($row['Name'] ?? ''));
        if ($name === '') continue;
        $unit = []; $box = [];
        foreach (['Code_1','Code_2','Code_3'] as $key) {
            $v = trim((string)($row[$key] ?? ''));
            if ($v !== '') $unit[] = $v;
        }
        // The new sheet has unit aliases only; no carton codes or packaging factors.
        $ceilingRaw = trim((string)($row[$columns[$store]] ?? ''));
        $ceiling = $ceilingRaw === '' ? 0 : (ctype_digit($ceilingRaw) ? (int)$ceilingRaw : null);
        $packaging = null;
        $id = substr(hash('sha256', implode("\x1f", [$category, $name, $type, ...$unit, ...$box])), 0, 24);
        // Duplicate catalogue rows must not be silently merged.
        if (isset($products[$id])) {
            throw new RuntimeException('Duplicate product identity in Tobacco Product List: ' . $name);
        }
        $products[$id] = [
            'id' => $id,
            'name' => $name,
            'category' => $category,
            'type' => $type,
            'unit_barcodes' => array_values(array_unique($unit)),
            'box_barcodes' => array_values(array_unique($box)),
            'packaging' => $packaging,
            'ceiling' => $type === 'AUTO' ? $ceiling : null
        ];
    }
    return $products;
}

function order_barcode_match(array $catalog, string $barcode, string $type): array
{
    // Match across BOTH eligible types to prevent cross-tab barcode collisions.
    $matches = [];
    foreach ($catalog as $product) {
        if (in_array($barcode, $product['unit_barcodes'], true)) {
            $matches[] = ['product' => $product, 'quantity' => 1];
        }
        if (in_array($barcode, $product['box_barcodes'], true)) {
            $matches[] = ['product' => $product, 'quantity' => $product['packaging']];
        }
    }
    if (count($matches) !== 1) {
        throw new InvalidArgumentException(count($matches) === 0
            ? 'Barcode not found among eligible catalogue products.'
            : 'Barcode matches multiple catalogue entries. Select the product by name instead.');
    }
    if ($matches[0]['product']['type'] !== $type) {
        throw new InvalidArgumentException('Barcode belongs to the other product type. Switch tabs to count it.');
    }
    if ($matches[0]['quantity'] === null || $matches[0]['quantity'] <= 0) {
        throw new InvalidArgumentException('Box barcode has no valid Packaging value. Correct the count manually.');
    }
    return $matches[0];
}

function order_response_products(array $catalog, array $counts): array
{
    $result = [];
    foreach ($catalog as $id => $product) {
        $count = (int)($counts[$product['type']][$id] ?? 0);
        $product['count'] = $count;
        $product['order_quantity'] = $product['type'] === 'AUTO' && $product['ceiling'] !== null
            ? max(0, $product['ceiling'] - $count)
            : ($product['type'] === 'MANUAL' ? $count : null);
        $result[] = $product;
    }
    usort($result, fn($a, $b) => strnatcasecmp($a['name'], $b['name']));
    return $result;
}
