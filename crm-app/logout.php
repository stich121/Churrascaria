<?php
require __DIR__ . '/auth.php';

if (!empty($_SESSION['funcionario_id'])) {
    Logger::audit('logout', ['user_id' => $_SESSION['funcionario_id'], 'app' => 'crm']);
}

encerrarSessao();

header('Location: ' . (isset($_GET['timeout']) ? 'index.php?timeout=1' : 'index.php'));
exit;
