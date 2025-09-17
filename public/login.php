<?php
require './config.php';
session_start();
header('Content-Type: application/json');
header("Access-Control-Allow-Origin: https://$LoginDomain");
header("Access-Control-Allow-Credentials: true");


// Demo-Userliste: username => passwordHash (SHA-256)


$input = json_decode(file_get_contents("php://input"), true);

// Login
if (isset($input['username']) && isset($input['password'])) {
    $username = $input['username'];
    $passwordHash = $input['password']; // Hash kommt schon vom Client

    // Prüfen ob User existiert
    if (isset($USERS[$username]) && $USERS[$username] === $passwordHash) {
        $_SESSION['user'] = $username;
        echo json_encode(['success' => true, 'message' => 'Login erfolgreich']);
    } else {
        echo json_encode(['success' => false, 'message' => 'Ungültiger Benutzername oder Passwort']);
    }
    exit;
} elseif (isset($input['action']) && $input['action'] === 'logout') {
    session_destroy();
    echo json_encode(['success' => true, 'message' => 'Abgemeldet']);
    exit;
}

// Logout
if (isset($input['action']) && $input['action'] === 'logout') {
    session_destroy();
    echo json_encode(['success' => true, 'message' => 'Abgemeldet']);
    exit;
}

// Session-Check
if (isset($_SESSION['user'])) {
    echo json_encode(['loggedin' => true, 'user' => $_SESSION['user']]);
} else {
    echo json_encode(['loggedin' => false]);
}
