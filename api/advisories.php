<?php
header("Content-Type: application/json");
require_once "test_db.php";
session_start();

$user = $_SESSION['user'] ?? null;
if (!$user) { echo json_encode(["success" => false, "message" => "Unauthorized"]); exit; }

$role = $user['role'] === "USER" ? "FARMER" : $user['role'];
$method = $_SERVER['REQUEST_METHOD'];
$input = json_decode(file_get_contents("php://input"), true);

if ($method === "GET") {
    $sql = "SELECT fr.*, fi.name as input_name,
            (SELECT COUNT(*) FROM reservations r WHERE r.recommendation_id = fr.recommendation_id AND r.status != 'Cancelled') as claimed_count
            FROM farming_recommendations fr
            LEFT JOIN farm_inputs fi ON fr.input_id = fi.input_id ";
            
    if ($role === "ADMIN" || $role === "OFFICER") {
        $stmt = $pdo->query($sql . " ORDER BY created_at DESC");
    } else {
        $stmt = $pdo->query($sql . " WHERE fr.status = 'Published' AND fr.expires_at > NOW() ORDER BY created_at DESC");
    }
    echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
    exit;
}

if ($method === "POST" || $method === "PUT") {
    if ($role !== "ADMIN" && $role !== "OFFICER") { echo json_encode(["success" => false]); exit; }
    
    $title = $input['title'] ?? 'Advisory';
    $text = $input['advisory_text'] ?? '';
    $status = $input['status'] ?? 'Draft';
    $ann_type = $input['announcement_type'] ?? 'Advisory';
    $input_id = !empty($input['input_id']) ? $input['input_id'] : null;
    $total_quota = !empty($input['total_quota']) ? $input['total_quota'] : null;
    $qty_pp = !empty($input['qty_per_person']) ? $input['qty_per_person'] : null;

    if ($method === "POST") {
        $stmt = $pdo->prepare("
            INSERT INTO farming_recommendations (title, advisory_text, announcement_type, input_id, total_quota, qty_per_person, status, created_at, expires_at) 
            VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), DATE_ADD(NOW(), INTERVAL 24 HOUR))
        ");
        echo json_encode(["success" => $stmt->execute([$title, $text, $ann_type, $input_id, $total_quota, $qty_pp, $status])]);
    } else {
        $stmt = $pdo->prepare("
            UPDATE farming_recommendations 
            SET title=?, advisory_text=?, announcement_type=?, input_id=?, total_quota=?, qty_per_person=?, status=?,
            expires_at = IF(? = 'Published', DATE_ADD(NOW(), INTERVAL 24 HOUR), expires_at) 
            WHERE recommendation_id = ?
        ");
        echo json_encode(["success" => $stmt->execute([$title, $text, $ann_type, $input_id, $total_quota, $qty_pp, $status, $status, $input['recommendation_id']])]);
    }
    exit;
}

if ($method === "DELETE") {
    $stmt = $pdo->prepare("DELETE FROM farming_recommendations WHERE recommendation_id = ?");
    echo json_encode(["success" => $stmt->execute([$input['recommendation_id']])]);
}
?>