<?php
echo json_encode(["received_token" => $_SERVER['HTTP_AUTHORIZATION'] ?? 'NO TOKEN RECEIVED']);