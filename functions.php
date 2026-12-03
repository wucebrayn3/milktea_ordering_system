<?php
function e($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}
function redirect(string $url = 'index.php'): never {
    header("Location: $url");
    exit;
}
function flash(string $message, string $type = 'success'): void {
    $_SESSION['flash'] = ['message' => $message, 'type' => $type];
}
function require_login(): void {
    if (empty($_SESSION['user'])) {
        flash('Please log in first.', 'warning');
        redirect('index.php?page=login');
    }
}
function require_role(array $roles): void {
    require_login();
    if (!in_array($_SESSION['user']['role'], $roles, true)) {
        http_response_code(403);
        exit('403 Forbidden: You do not have permission to access this page.');
    }
}
function csrf_field(): string {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return '<input type="hidden" name="csrf" value="' . e($_SESSION['csrf']) . '">';
}
function verify_csrf(): void {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $sent = $_POST['csrf'] ?? '';
        if (!$sent || !hash_equals($_SESSION['csrf'] ?? '', $sent)) {
            http_response_code(419);
            exit('Your session expired. Refresh the page and try again.');
        }
    }
}
function current_user(): ?array {
    return $_SESSION['user'] ?? null;
}
function money($amount): string {
    return '₱' . number_format((float)$amount, 2);
}
function log_stock(PDO $pdo, int $ingredientId, float $change, string $reason, ?int $orderId = null): void {
    $stmt = $pdo->prepare("INSERT INTO stock_movements (ingredient_id, quantity_change, reason, order_id, user_id) VALUES (?, ?, ?, ?, ?)");
    $stmt->execute([$ingredientId, $change, $reason, $orderId, current_user()['id'] ?? null]);
}
