<?php
header("Content-Type: application/json");
require_once "test_db.php";

session_start();
$user = $_SESSION['user'] ?? null;

if (!$user) {
    echo json_encode(["success" => false, "message" => "Unauthorized"]);
    exit;
}

$user_role = $user['role'];
if ($user_role === "USER") {
    $user_role = "FARMER";
}
$user_coop = $user['cooperative_id'] ?? null;

$method = $_SERVER['REQUEST_METHOD'];
$input = json_decode(file_get_contents("php://input"), true);

// ======================================================
// GET — FETCH FARMERS
// ======================================================

$pdo->query("
    UPDATE cooperatives c
    SET members_count = (
        SELECT COUNT(*) 
        FROM farmer_cooperative fc 
        WHERE fc.cooperative_id = c.cooperative_id
    )
");


if ($method === "GET") {

    // Fetch cooperatives list
    if (isset($_GET['type']) && $_GET['type'] === "cooperatives") {
        $stmt = $pdo->query("SELECT * FROM cooperatives ORDER BY name ASC");
        echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
        exit;
    }

    // ADMIN & OFFICER → see ALL farmers with cooperative name
    if ($user_role === "ADMIN" || $user_role === "OFFICER") {
        $stmt = $pdo->query("
            SELECT 
                f.*,
                c.name AS cooperative
            FROM farmers f
            LEFT JOIN farmer_cooperative fc ON fc.farmer_id = f.farmer_id
            LEFT JOIN cooperatives c ON c.cooperative_id = fc.cooperative_id
            ORDER BY f.full_name ASC
        ");
        echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
        exit;
    }

    // COOPERATIVE → see ONLY their coop members
    if ($user_role === "COOPERATIVE") {
        $stmt = $pdo->prepare("
            SELECT 
                f.*,
                c.name AS cooperative
            FROM farmers f
            JOIN farmer_cooperative fc ON fc.farmer_id = f.farmer_id
            JOIN cooperatives c ON c.cooperative_id = fc.cooperative_id
            WHERE fc.cooperative_id = ?
            ORDER BY f.full_name ASC
        ");
        $stmt->execute([$user_coop]);

        echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
        exit;
    }

    // FARMER → see ONLY their own profile (Ensure we pull all data via LEFT JOIN)
    if ($user_role === "FARMER") {
        $stmt = $pdo->prepare("
            SELECT 
                f.*,
                c.name AS cooperative
            FROM farmers f
           LEFT JOIN farmer_cooperative fc ON fc.farmer_id = f.farmer_id
           LEFT JOIN cooperatives c ON c.cooperative_id = fc.cooperative_id
            WHERE f.user_id = ?
        ");
        $stmt->execute([$user['user_id']]);

        echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
        exit;
    }

    echo json_encode([]);
    exit;
}

if ($method === "PUT") {
    $id = $input['farmer_id'];

    // Modify PUT Permissions for FARMER role and validate ownership
    if ($user_role === "FARMER") {
        $checkStmt = $pdo->prepare("SELECT user_id, farm_size_ha FROM farmers WHERE farmer_id = ?");
        $checkStmt->execute([$id]);
        $currentFarmer = $checkStmt->fetch(PDO::FETCH_ASSOC);

        if (!$currentFarmer || $currentFarmer['user_id'] != $user['user_id']) {
            echo json_encode(["success" => false, "message" => "Access denied: You can only edit your own profile."]);
            exit;
        }

        // Restrict farmers from changing their owned land size (only admins/officers can)
        $input['farm_size_ha'] = $currentFarmer['farm_size_ha'];
        
    } elseif ($user_role !== "ADMIN" && $user_role !== "OFFICER") {
        echo json_encode(["success" => false, "message" => "Access denied"]);
        exit;
    }

    $stmt = $pdo->prepare("
        UPDATE farmers SET 
            full_name=?, contact_number=?, farm_location=?, 
            farm_size_ha=?, farm_type=?, status=?
        WHERE farmer_id=?
    ");

    $stmt->execute([
        $input['full_name'],
        $input['contact_number'],
        $input['farm_location'],
        $input['farm_size_ha'],
        $input['farm_type'],
        $input['status'],
        $id
    ]);

    // Update cooperative link
    $pdo->prepare("DELETE FROM farmer_cooperative WHERE farmer_id=?")->execute([$id]);

    if (!empty($input['cooperative_id'])) {
        $pdo->prepare("
            INSERT INTO farmer_cooperative (farmer_id, cooperative_id)
            VALUES (?, ?)
        ")->execute([$id, $input['cooperative_id']]);
    }

    echo json_encode(["success" => true]);
    exit;
}

if ($method === "DELETE") {
    if ($user_role !== "ADMIN") {
        echo json_encode(["success" => false, "message" => "Access denied"]);
        exit;
    }

    $id = $input['farmer_id'];

    $pdo->prepare("DELETE FROM farmer_cooperative WHERE farmer_id=?")->execute([$id]);
    $pdo->prepare("DELETE FROM farmers WHERE farmer_id=?")->execute([$id]);

    echo json_encode(["success" => true]);
    exit;
}


// ======================================================
// POST — REGISTER NEW FARMER & LINKED USER ACCOUNT
// ======================================================
if ($method === "POST") {

    if ($user_role !== "ADMIN" && $user_role !== "OFFICER") {
        echo json_encode(["success" => false, "message" => "Access denied"]);
        exit;
    }

    // ======================================================
    // NEW CONDITION: Link Existing User to Farmer Profile
    // ======================================================
    if (isset($input['action']) && $input['action'] === 'link_existing_user') {
        $target_user_id = $input['user_id'] ?? null;
        $contact_number = $input['contact_number'] ?? "";
        $farm_location = $input['farm_location'] ?? "";
        $farm_size_ha = $input['farm_size_ha'] ?? null;
        $farm_type = $input['farm_type'] ?? "";
        
        if (!$target_user_id) {
            echo json_encode(["success" => false, "message" => "Target user ID is required."]);
            exit;
        }

        try {
            // Get full name from users table
            $nameStmt = $pdo->prepare("SELECT full_name FROM users WHERE user_id = ?");
            $nameStmt->execute([$target_user_id]);
            $userData = $nameStmt->fetch(PDO::FETCH_ASSOC);

            if (!$userData) {
                echo json_encode(["success" => false, "message" => "User not found."]);
                exit;
            }

            // Check if already linked
            $checkStmt = $pdo->prepare("SELECT farmer_id FROM farmers WHERE user_id = ?");
            $checkStmt->execute([$target_user_id]);
            if ($checkStmt->fetch()) {
                echo json_encode(["success" => true, "message" => "User is already linked to a farmer profile."]);
                exit;
            }

            $stmt = $pdo->prepare("
                INSERT INTO farmers (user_id, full_name, contact_number, farm_location, farm_size_ha, farm_type, status)
                VALUES (?, ?, ?, ?, ?, ?, 'Active')
            ");

            $stmt->execute([
                $target_user_id,
                $userData['full_name'],
                $contact_number,
                $farm_location,
                $farm_size_ha,
                $farm_type
            ]);

            echo json_encode(["success" => true, "message" => "Farmer profile completed successfully."]);
            exit;

        } catch (Exception $e) {
            echo json_encode(["success" => false, "message" => "Linking failed: " . $e->getMessage()]);
            exit;
        }
    }


    // ======================================================
    // STANDARD CONDITION: Create New User & Farmer Profile
    // ======================================================
    $full_name = $input['full_name'] ?? "";
    $contact_number = $input['contact_number'] ?? "";
    $farm_location = $input['farm_location'] ?? "";
    $farm_size_ha = $input['farm_size_ha'] ?? null;
    $farm_type = $input['farm_type'] ?? "";
    $cooperative_id = $input['cooperative_id'] ?? null;
    $status = $input['status'] ?? "Active";
    
    // New fields for the user account
    $username = $input['username'] ?? "";
    $password = $input['password'] ?? "";
    
    // REVISED: Grab email from payload
    $email = $input['email'] ?? null; 

    if (!$username || !$password) {
        echo json_encode(["success" => false, "message" => "Username and password are required to create the linked user account."]);
        exit;
    }

    // Normalize cooperative_id
    if ($cooperative_id === "" || $cooperative_id === "undefined") {
        $cooperative_id = null;
    }

    try {
        $pdo->beginTransaction();

        // 1. Create the User Account first (REVISED: Added email field)
        $password_hash = password_hash($password, PASSWORD_DEFAULT);
        $userStmt = $pdo->prepare("
            INSERT INTO users (full_name, username, password_hash, email, role, status)
            VALUES (?, ?, ?, ?, 'USER', ?)
        ");
        $userStmt->execute([$full_name, $username, $password_hash, $email, $status]);
        
        // Grab the ID of the user we just created
        $new_user_id = $pdo->lastInsertId();

        // 2. Insert Farmer with the linked user_id
        $stmt = $pdo->prepare("
            INSERT INTO farmers (user_id, full_name, contact_number, farm_location, farm_size_ha, farm_type, status)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ");

        $stmt->execute([
            $new_user_id,
            $full_name,
            $contact_number,
            $farm_location,
            $farm_size_ha,
            $farm_type,
            $status
        ]);

        $farmer_id = $pdo->lastInsertId();

        // 3. Insert cooperative link
        if ($cooperative_id !== null) {
            $stmt2 = $pdo->prepare("
                INSERT INTO farmer_cooperative (farmer_id, cooperative_id)
                VALUES (?, ?)
            ");
            $stmt2->execute([$farmer_id, $cooperative_id]);
        }

        $pdo->commit();
        echo json_encode(["success" => true, "message" => "Farmer and linked user registered successfully"]);
        exit;

    } catch (Exception $e) {
        $pdo->rollBack();
        // Catch duplicate username/email errors
        if ($e->getCode() == 23000) {
            echo json_encode(["success" => false, "message" => "Username or Email already exists. Please choose a different one."]);
        } else {
            echo json_encode(["success" => false, "message" => "Registration failed: " . $e->getMessage()]);
        }
        exit;
    }
}