<?php

require_once './config.php';

$pdo = new PDO("mysql:host=$DB_Host;dbname=$DB_Name;charset=utf8", $DB_User, $DB_Pass);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

function loginUser($username, $passwordHash)
{
    global $pdo;

    $stmt = $pdo->prepare("SELECT Password, Email FROM Users WHERE Username = :username OR Email = :username");
    $stmt->bindParam(':username', $username);
    $stmt->execute();
    $result = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($result && $result['Password'] === $passwordHash) {
        $_SESSION['username'] = $username;
        return true;
    } else {
        return false;
    }
}
