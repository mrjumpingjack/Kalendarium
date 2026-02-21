<?php

require './auth.php';
require_once './config.php';

header('Content-Type: application/json; charset=utf-8');

// echo USERS from config.php
echo json_encode(['ok' => true, 'users' => GetUserNames()]);
