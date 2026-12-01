<?php
// Entrada do app do CRM: tela de login (mesmos usuários e senhas do site, sessão própria).
// Logado e com acesso, vai direto para as conversas.
require __DIR__ . '/auth.php';
require __DIR__ . '/conexao.php';

$voltar = crmDestinoSeguro($_GET['voltar'] ?? $_POST['voltar'] ?? null) ?? 'crm.php';

if (funcionarioLogado() && crmPodeUsar()) {
    header('Location: ' . $voltar);
    exit;
}

$erro = isset($_GET['timeout']) ? 'Sua sessão foi encerrada por inatividade.' : '';
$ip = clienteIp();
$bloqueioRestante = verificarBloqueioLogin($pdo, $ip);

if ($bloqueioRestante > 0) {
    $erro = 'Muitas tentativas de login. Tente novamente em ' . ceil($bloqueioRestante / 60) . ' minuto(s).';
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $usuario = trim((string) ($_POST['usuario'] ?? ''));
    $senha = (string) ($_POST['senha'] ?? '');

    $stmt = $pdo->prepare('SELECT id, nome, senha_hash, nivel, ativo FROM funcionarios WHERE usuario = ?');
    $stmt->execute([$usuario]);
    $funcionario = $stmt->fetch();

    if ($funcionario && (int) $funcionario['ativo'] === 1 && password_verify($senha, $funcionario['senha_hash'])) {
        limparTentativasLogin($pdo, $ip);
        session_regenerate_id(true);
        $_SESSION['funcionario_id'] = $funcionario['id'];
        $_SESSION['funcionario_nome'] = $funcionario['nome'];
        $_SESSION['funcionario_nivel'] = (int) $funcionario['nivel'];
        $_SESSION['funcionario_usuario'] = $usuario;

        if (!crmPodeUsar()) {
            Logger::warn('Login no app do CRM sem acesso', ['action' => 'crm_app_sem_acesso', 'usuario' => $usuario]);
            encerrarSessao();
            session_start();
            $erro = 'Seu usuário ainda não tem acesso ao CRM. Fale com o responsável pelo sistema.';
        } else {
            registrarAtividadeUsuario();
            Logger::audit('login_success', ['usuario' => $usuario, 'app' => 'crm']);
            header('Location: ' . $voltar);
            exit;
        }
    } else {
        registrarTentativaFalhaLogin($pdo, $ip);
        Logger::warn('Tentativa de login falhou', ['action' => 'login_failed', 'usuario' => $usuario, 'app' => 'crm']);
        $erro = 'Usuário ou senha incorretos.';
    }
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Entrar - <?= e(CRM_APP_NOME) ?></title>
    <link rel="stylesheet" href="style.css?v=<?= e(CRM_APP_VERSAO) ?>">
    <?php include __DIR__ . '/pwa-head.php'; ?>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
</head>
<body class="crm-app-login">
    <section class="login-funcionario">
        <div class="login-card">
            <img src="icons/icon-192.png" alt="" class="crm-app-login-icone" width="72" height="72">
            <h2><?= e(CRM_APP_NOME) ?></h2>
            <p class="login-subtitle">WhatsApp, Messenger e Instagram da equipe. Use o mesmo usuário e senha do sistema de reservas.</p>

            <form method="post" action="index.php">
                <?php if ($voltar !== 'crm.php'): ?><input type="hidden" name="voltar" value="<?= e($voltar) ?>"><?php endif; ?>
                <label for="usuario">Usuário</label>
                <input type="text" id="usuario" name="usuario" placeholder="Digite seu usuário" required autocomplete="username" <?= $bloqueioRestante > 0 ? 'disabled' : '' ?>>

                <label for="senha">Senha</label>
                <div class="campo-senha">
                    <input type="password" id="senha" name="senha" placeholder="Digite sua senha" required autocomplete="current-password" <?= $bloqueioRestante > 0 ? 'disabled' : '' ?>>
                    <button type="button" class="toggle-senha" data-target="senha" aria-label="Mostrar senha">
                        <i class="fa-solid fa-eye"></i>
                    </button>
                </div>

                <?php if ($erro !== ''): ?>
                    <p class="login-erro"><?= e($erro) ?></p>
                <?php endif; ?>

                <button type="submit" class="btn btn-primary" <?= $bloqueioRestante > 0 ? 'disabled' : '' ?>><i class="fa-solid fa-right-to-bracket"></i>Entrar</button>
            </form>

            <button type="button" class="crm-app-instalar btn-link" data-crm-instalar hidden><i class="fa-solid fa-download"></i> Instalar o app neste aparelho</button>
            <p class="crm-app-versao">Versão <?= e(CRM_APP_VERSAO) ?></p>
        </div>
    </section>

    <script>
        document.querySelectorAll('.toggle-senha').forEach(function (botao) {
            botao.addEventListener('click', function () {
                var input = document.getElementById(botao.dataset.target);
                var icone = botao.querySelector('i');
                var mostrando = input.type === 'text';
                input.type = mostrando ? 'password' : 'text';
                icone.classList.toggle('fa-eye', mostrando);
                icone.classList.toggle('fa-eye-slash', !mostrando);
                botao.setAttribute('aria-label', mostrando ? 'Mostrar senha' : 'Ocultar senha');
            });
        });
    </script>
</body>
</html>
