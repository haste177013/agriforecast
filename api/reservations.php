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
    // ADMIN: View who reserved what for a specific announcement
    if ($role === "ADMIN" || $role === "OFFICER") {
        $rec_id = $_GET['recommendation_id'] ?? null;
        if ($rec_id) {
            $stmt = $pdo->prepare("
                SELECT r.*, f.full_name as farmer_name 
                FROM reservations r
                JOIN farmers f ON r.farmer_id = f.farmer_id
                WHERE r.recommendation_id = ?
                ORDER BY r.created_at ASC
            ");
            $stmt->execute([$rec_id]);
            echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
        }
        exit;
    }
    // FARMER: Fetch their own reservations so we can update their UI button
    if ($role === "FARMER") {
        $stmt = $pdo->prepare("SELECT farmer_id FROM farmers WHERE user_id = ?");
        $stmt->execute([$user['user_id']]);
        $farmer = $stmt->fetch();
        if($farmer) {
            // REVISED: Included reservation_id and status to allow frontend to check for "Claimed" and trigger deletion
            $st = $pdo->prepare("SELECT reservation_id, recommendation_id, status FROM reservations WHERE farmer_id = ?");
            $st->execute([$farmer['farmer_id']]);
            echo json_encode($st->fetchAll(PDO::FETCH_ASSOC));
        } else {
            echo json_encode([]);
        }
        exit;
    }
}

if ($method === "POST") { // Farmer clicks "Reserve"
    if ($role !== "FARMER") { echo json_encode(["success" => false, "message" => "Only farmers can reserve."]); exit; }
    
    $rec_id = $input['recommendation_id'];
    
    $stmt = $pdo->prepare("SELECT farmer_id FROM farmers WHERE user_id = ?");
    $stmt->execute([$user['user_id']]);
    $farmer = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$farmer) { echo json_encode(["success" => false, "message" => "No linked farmer profile."]); exit; }
    
    try {
        $pdo->beginTransaction();
        
        // 1. Prevent double booking
        $check = $pdo->prepare("SELECT * FROM reservations WHERE recommendation_id = ? AND farmer_id = ?");
        $check->execute([$rec_id, $farmer['farmer_id']]);
        if ($check->rowCount() > 0) throw new Exception("You have already reserved this item.");
        
        // 2. Lock quota check
        $rec = $pdo->prepare("
            SELECT total_quota, qty_per_person, 
                   (SELECT COUNT(*) FROM reservations WHERE recommendation_id = ?) as current_res
            FROM farming_recommendations WHERE recommendation_id = ?
        ");
        $rec->execute([$rec_id, $rec_id]);
        $recData = $rec->fetch(PDO::FETCH_ASSOC);
        
        if (!$recData) throw new Exception("Announcement not found.");
        if ($recData['current_res'] >= $recData['total_quota']) throw new Exception("Quota is full.");

        // 3. Confirm Reservation
        $insert = $pdo->prepare("INSERT INTO reservations (recommendation_id, farmer_id, quantity) VALUES (?, ?, ?)");
        $insert->execute([$rec_id, $farmer['farmer_id'], $recData['qty_per_person']]);
        
        $pdo->commit();
        echo json_encode(["success" => true, "message" => "Reserved successfully."]);
    } catch (Exception $e) {
        $pdo->rollBack();
        echo json_encode(["success" => false, "message" => $e->getMessage()]);
    }
    exit;
}

if ($method === "PUT") { // Admin clicks "Mark Claimed"
    if ($role !== "ADMIN" && $role !== "OFFICER") { echo json_encode(["success" => false]); exit; }
    $res_id = $input['reservation_id'];
    
    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare("
            SELECT r.*, adv.input_id, adv.title 
            FROM reservations r 
            JOIN farming_recommendations adv ON r.recommendation_id = adv.recommendation_id 
            WHERE r.reservation_id = ?
        ");
        $stmt->execute([$res_id]);
        $res = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if ($res && $res['status'] === 'Reserved') {
            // 1. Mark as Claimed
            $upd = $pdo->prepare("UPDATE reservations SET status = 'Claimed' WHERE reservation_id = ?");
            $upd->execute([$res_id]);
            
            // 2. Log in official Distributions tracking
            $dist = $pdo->prepare("INSERT INTO distributions (input_id, farmer_id, distributed_by, quantity, program, distribution_date, remarks)
                                   VALUES (?, ?, ?, ?, ?, CURDATE(), 'Claimed from online reservation')");
            $dist->execute([$res['input_id'], $res['farmer_id'], $user['user_id'], $res['quantity'], $res['title']]);
            
            // 3. Auto-deduct from Inventory
            $deduct = $pdo->prepare("UPDATE farm_inputs SET stock_quantity = stock_quantity - ? WHERE input_id = ?");
            $deduct->execute([$res['quantity'], $res['input_id']]);
        }
        $pdo->commit();
        echo json_encode(["success" => true]);
    } catch (Exception $e) {
        $pdo->rollBack();
        echo json_encode(["success" => false, "message" => "Error processing claim."]);
    }
    exit;
}

// ======================================================
// NEW BLOCK: DELETE — FARMER DISMISSES CLAIMED RESERVATION
// ======================================================
if ($method === "DELETE") { 
    if ($role !== "FARMER") { 
        echo json_encode(["success" => false, "message" => "Only farmers can dismiss their records."]); 
        exit; 
    }
    
    $res_id = $input['reservation_id'] ?? null;
    $rec_id = $input['recommendation_id'] ?? null;
    
    $stmt = $pdo->prepare("SELECT farmer_id FROM farmers WHERE user_id = ?");
    $stmt->execute([$user['user_id']]);
    $farmer = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$farmer) { 
        echo json_encode(["success" => false, "message" => "No linked farmer profile."]); 
        exit; 
    }
    
    try {
        // Only allow deletion if the reservation is already processed ('Claimed')
        if ($res_id) {
            $del = $pdo->prepare("DELETE FROM reservations WHERE reservation_id = ? AND farmer_id = ? AND status = 'Claimed'");
            $del->execute([$res_id, $farmer['farmer_id']]);
        } elseif ($rec_id) {
            // Fallback just in case UI passes recommendation_id instead of reservation_id
            $del = $pdo->prepare("DELETE FROM reservations WHERE recommendation_id = ? AND farmer_id = ? AND status = 'Claimed'");
            $del->execute([$rec_id, $farmer['farmer_id']]);
        }
        
        echo json_encode(["success" => true, "message" => "Reservation record dismissed."]);
    } catch (Exception $e) {
        echo json_encode(["success" => false, "message" => "Error dismissing reservation."]);
    }
    exit;
}
?>