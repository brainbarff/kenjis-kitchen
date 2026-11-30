<?php
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

require_once dirname(__DIR__, 2) . '/config/db.php';
require_once dirname(__DIR__, 2) . '/config/config.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';
require_once dirname(__DIR__, 2) . '/config/bilao-pricing.php';
require_once dirname(__DIR__, 2) . '/api/price_helpers.php';
require_once dirname(__DIR__, 2) . '/includes/gcash_verification.php';

processPendingPriceUpdates($conn);
expire_overdue_gcash_orders($conn);

function menu_json($data, $code = 200)
{
    http_response_code($code);
    echo json_encode($data);
    exit;
}

$action = $_GET['action'] ?? 'items';
$placeholder = BASE_URL . '/assets/img/food-placeholder.svg';

try {
    if ($action === 'categories') {
        $stmt = $conn->query("SELECT id, category_name AS name FROM categories WHERE status = 'Active' ORDER BY sort_order ASC, category_name ASC");
        $categories = $stmt->fetchAll();
        foreach ($categories as &$c) {
            $c['id'] = (int)$c['id'];
        }
        unset($c);
        menu_json(['status' => 'success', 'data' => $categories]);
    }

    if ($action === 'items') {
        $categoryId = filter_var($_GET['category_id'] ?? null, FILTER_VALIDATE_INT);
        $search = trim((string)($_GET['q'] ?? ''));

        $sql = "SELECT m.id, m.category_id, c.category_name, 
                       LOWER(REPLACE(REPLACE(REPLACE(c.category_name, ' & ', '_'), ' ', '_'), '-', '_')) AS category_slug,
                       m.item_name AS name, m.description, m.price, m.promo_price, m.promo_start, m.promo_end, m.image, m.availability, m.stock
                FROM menu_items m
                JOIN categories c ON c.id = m.category_id
                WHERE m.is_archived = 0
                  AND c.status = 'Active'";
        $params = [];

        if ($categoryId) {
            $sql .= " AND m.category_id = ?";
            $params[] = $categoryId;
        }
        if ($search !== '') {
            $sql .= " AND (m.item_name LIKE ? OR m.description LIKE ?)";
            $like = '%' . $search . '%';
            $params[] = $like;
            $params[] = $like;
        }

        $sql .= " ORDER BY c.sort_order ASC, m.sort_order ASC, m.item_name ASC";
        $stmt = $conn->prepare($sql);
        $stmt->execute($params);
        $items = $stmt->fetchAll();
        kk_sale_stock($conn, $items);

        $filteredItems = [];
        $bilaoVariantInfo = resolve_bilao_variant_states($conn);
        $today = date('Y-m-d');
        foreach ($items as $item) {
            $isBilaoCat = ($item['category_name'] === 'Bilao Favorites');
            $bilaoDish = $isBilaoCat ? bilao_dish_from_menu_name((string)$item['name']) : null;
            $isDrinksCat = ($item['category_name'] === 'Drinks');
            $isGroupedOneLiterDrink = $isDrinksCat && is_one_liter_grouped_drink_name((string)$item['name']);

            // Defend Bilao category: items under Bilao Favorites MUST be recognized Bilao dishes with at least one unarchived variant
            if ($isBilaoCat) {
                if (!$bilaoDish || !isset($bilaoVariantInfo[$bilaoDish]) || !empty($bilaoVariantInfo[$bilaoDish]['all_variants_archived'])) {
                    continue;
                }
            }

            // Assorted 1L Bottled Drink is retired in favor of the four independent 1L drink products
            if ($isGroupedOneLiterDrink) {
                continue;
            }

            $item['id'] = (int)$item['id'];
            $item['category_id'] = (int)$item['category_id'];
            $item['stock'] = (int)$item['stock'];
            $item['is_archived'] = 0;
            $item['price'] = (float)$item['price'];
            $item['promo_price'] = $item['promo_price'] !== null ? (float)$item['promo_price'] : null;
            $item['effective_price'] = $item['price'];
            $item['is_promo'] = false;
            if ($item['promo_price'] !== null && $item['promo_start'] !== null && $item['promo_end'] !== null && $today >= $item['promo_start'] && $today <= $item['promo_end']) {
                $item['effective_price'] = $item['promo_price'];
                $item['is_promo'] = true;
            }
            $item['is_available'] = ($item['stock'] > 0 && $item['availability'] === 'Available') ? 1 : 0;
            $imageUrl = menu_image_url($item['image'] ?? '');
            $item['image_url'] = $imageUrl !== '' ? $imageUrl : $placeholder;
            $item['bilao_dish'] = $bilaoDish;

            if ($isBilaoCat && $bilaoDish !== null) {
                $item['bilao_size'] = bilao_size_from_menu_name((string)$item['name']);
                $item['archived_bilao_sizes'] = $bilaoVariantInfo[$bilaoDish]['archived_sizes'] ?? [];
                $item['bilao_variants'] = $bilaoVariantInfo[$bilaoDish]['variants'] ?? [];
                $item['tray_image_url'] = $bilaoVariantInfo[$bilaoDish]['tray_image_url'] ?? $item['image_url'];
                $item['bilao_image_url'] = $bilaoVariantInfo[$bilaoDish]['bilao_image_url'] ?? $item['image_url'];
            }

            $filteredItems[] = $item;
        }

        menu_json([
            'status' => 'success',
            'count' => count($filteredItems),
            'data' => $filteredItems,
            'bilao_groups' => $bilaoVariantInfo
        ]);
    }

    menu_json(['status' => 'error', 'message' => 'Invalid action.'], 400);
} catch (Throwable $e) {
    menu_json(['status' => 'error', 'message' => 'Unable to load menu data.'], 500);
}
