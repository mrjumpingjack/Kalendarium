<?php

require './auth.php';
require_once './config.php';
require_once './loadRights.php';


header('Content-Type: application/json; charset=utf-8');

//Post user and load user rights using loadRights.php
$username = $_SESSION['username'];
$rights = loadUserRights($username);
echo json_encode(['ok' => true, 'rights' => $rights, 'username' => $username]);
