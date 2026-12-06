<?php
declare(strict_types=1);

header('Content-Type: application/json');

require_once __DIR__ . '/../../src/db.php';

function respond(int $status, $data): void
{
    http_response_code($status);
    echo json_encode($data);
    exit;
}

function format_product(array $row): array
{
    return [
        'id'    => (int)$row['id'],
        'name'  => (string)$row['name'],
        'price' => (float)$row['price'],
        'stock' => (int)$row['stock'],
    ];
}

function get_id(): ?int
{
    if (!isset($_GET['id']) || !is_string($_GET['id'])) {
        return null;
    }
    $id = $_GET['id'];
    if (!ctype_digit($id) || strlen($id) > 18) {
        return null;
    }
    $n = (int)$id;
    return $n > 0 ? $n : null;
}

function read_json_body(): ?array
{
    $raw = file_get_contents('php://input');
    $data = json_decode($raw === false ? '' : $raw, true);
    return is_array($data) ? $data : null;
}

function validate(array $in): array
{
    $errors = [];
    $clean = [];

    if (!array_key_exists('name', $in) || !is_string($in['name'])) {
        $errors['name'] = 'required';
    } else {
        $name = trim($in['name']);
        $len = mb_strlen($name);
        if ($len < 1 || $len > 100) {
            $errors['name'] = 'must be 1-100 characters';
        } else {
            $clean['name'] = $name;
        }
    }

    if (!array_key_exists('price', $in)) {
        $errors['price'] = 'required';
    } elseif (!is_int($in['price']) && !is_float($in['price'])) {
        $errors['price'] = 'must be a number';
    } elseif ($in['price'] < 0 || !is_finite((float)$in['price'])) {
        $errors['price'] = 'must be >= 0';
    } else {
        $clean['price'] = (float)$in['price'];
    }

    if (!array_key_exists('stock', $in) || $in['stock'] === null) {
        $clean['stock'] = 0;
    } elseif (!is_int($in['stock'])) {
        $errors['stock'] = 'must be an integer';
    } elseif ($in['stock'] < 0) {
        $errors['stock'] = 'must be >= 0';
    } else {
        $clean['stock'] = $in['stock'];
    }

    return [$clean, $errors];
}

function find_product(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare('SELECT id, name, price, stock FROM products WHERE id = :id');
    $stmt->execute([':id' => $id]);
    $row = $stmt->fetch();
    return $row ? format_product($row) : null;
}

try {
    $pdo = db();
    $method = $_SERVER['REQUEST_METHOD'];

    switch ($method) {
        case 'GET':
            if (isset($_GET['id'])) {
                $id = get_id();
                $product = $id === null ? null : find_product($pdo, $id);
                if ($product === null) {
                    respond(404, ['error' => 'not found']);
                }
                respond(200, $product);
            }

            $stmt = $pdo->prepare('SELECT id, name, price, stock FROM products ORDER BY id');
            $stmt->execute();
            respond(200, array_map('format_product', $stmt->fetchAll()));

        case 'POST':
            $body = read_json_body();
            if ($body === null) {
                respond(422, ['error' => 'validation', 'fields' => ['body' => 'must be a JSON object']]);
            }
            [$data, $errors] = validate($body);
            if ($errors) {
                respond(422, ['error' => 'validation', 'fields' => $errors]);
            }

            $stmt = $pdo->prepare('INSERT INTO products (name, price, stock) VALUES (:name, :price, :stock)');
            $stmt->execute([
                ':name'  => $data['name'],
                ':price' => $data['price'],
                ':stock' => $data['stock'],
            ]);
            $newId = (int)$pdo->lastInsertId();
            respond(201, find_product($pdo, $newId));

        case 'PUT':
            $id = get_id();
            $existing = $id === null ? null : find_product($pdo, $id);
            if ($existing === null) {
                respond(404, ['error' => 'not found']);
            }

            $body = read_json_body();
            if ($body === null) {
                respond(422, ['error' => 'validation', 'fields' => ['body' => 'must be a JSON object']]);
            }

            $merged = array_merge(
                ['name' => $existing['name'], 'price' => $existing['price'], 'stock' => $existing['stock']],
                $body
            );
            [$data, $errors] = validate($merged);
            if ($errors) {
                respond(422, ['error' => 'validation', 'fields' => $errors]);
            }

            $stmt = $pdo->prepare('UPDATE products SET name = :name, price = :price, stock = :stock WHERE id = :id');
            $stmt->execute([
                ':name'  => $data['name'],
                ':price' => $data['price'],
                ':stock' => $data['stock'],
                ':id'    => $id,
            ]);
            respond(200, find_product($pdo, $id));

        case 'DELETE':
            $id = get_id();
            if ($id === null || find_product($pdo, $id) === null) {
                respond(404, ['error' => 'not found']);
            }
            $stmt = $pdo->prepare('DELETE FROM products WHERE id = :id');
            $stmt->execute([':id' => $id]);
            respond(200, ['deleted' => true]);

        default:
            header('Allow: GET, POST, PUT, DELETE');
            respond(405, ['error' => 'method not allowed']);
    }
} catch (Throwable $e) {
    respond(500, ['error' => 'server error']);
}