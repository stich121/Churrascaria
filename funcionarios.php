<?php
require __DIR__ . '/auth.php';
require __DIR__ . '/../config.php';
exigirNivel(NIVEL_GERENTE);

$nivelLogado = nivelFuncionario();
$idLogado = (int) $_SESSION['funcionario_id'];
$erro = '';
$sucesso = '';

function nivelMaximoQuePodeCriar(int $nivelLogado): int
{
    return $nivelLogado >= NIVEL_SUPERIOR ? NIVEL_SUPERIOR : NIVEL_ATENDENTE;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verificarCsrf();
    $acao = $_POST['acao'] ?? '';

    if ($acao === 'criar') {
        $nome = trim($_POST['nome'] ?? '');
        $usuario = trim($_POST['usuario'] ?? '');
        $senha = $_POST['senha'] ?? '';
        $nivelNovo = (int) ($_POST['nivel'] ?? 0);

        if ($nome === '' || $usuario === '' || strlen($senha) < 6) {
            $erro = 'Preencha nome, usuário e uma senha com pelo menos 6 caracteres.';
        } elseif ($nivelNovo < NIVEL_ATENDENTE || $nivelNovo > nivelMaximoQuePodeCriar($nivelLogado)) {
            $erro = 'Você não tem permissão para cadastrar um funcionário desse nível.';
        } else {
            $stmt = $pdo->prepare('SELECT id FROM funcionarios WHERE usuario = ?');
            $stmt->execute([$usuario]);

            if ($stmt->fetch()) {
                $erro = 'Esse nome de usuário já está em uso.';
            } else {
                $hash = password_hash($senha, PASSWORD_DEFAULT);
                $stmt = $pdo->prepare('INSERT INTO funcionarios (nome, usuario, senha_hash, nivel) VALUES (?, ?, ?, ?)');
                $stmt->execute([$nome, $usuario, $hash, $nivelNovo]);
                $idFuncionarioCriado = (int) $pdo->lastInsertId();
                $funcionarioCriado = historicoBuscarRegistro($pdo, 'funcionario', $idFuncionarioCriado);
                registrarHistorico($pdo, 'funcionario', $idFuncionarioCriado, 'criou', historicoDescrever('funcionario', $funcionarioCriado), null, $funcionarioCriado);
                Logger::audit('funcionario_criado', [
                    'funcionario_id' => $idFuncionarioCriado,
                    'usuario' => $usuario,
                    'nivel' => $nivelNovo,
                ]);
                $sucesso = 'Funcionário cadastrado com sucesso.';
            }
        }
    }

    if ($acao === 'editar_funcionario' && $nivelLogado >= NIVEL_SUPERIOR) {
        $idAlvo = (int) ($_POST['id'] ?? 0);
        $nome = trim($_POST['nome'] ?? '');
        $usuario = trim($_POST['usuario'] ?? '');
        $nivelNovo = (int) ($_POST['nivel'] ?? 0);
        $senha = $_POST['senha'] ?? '';

        if ($idAlvo < 1 || $nome === '' || $usuario === '') {
            $erro = 'Preencha nome e usuário do funcionário.';
        } elseif (!in_array($nivelNovo, [NIVEL_ATENDENTE, NIVEL_GERENTE, NIVEL_SUPERIOR], true)) {
            $erro = 'Escolha um nível de acesso válido.';
        } elseif ($senha !== '' && strlen($senha) < 6) {
            $erro = 'A nova senha precisa ter pelo menos 6 caracteres.';
        } else {
            $stmt = $pdo->prepare('SELECT id FROM funcionarios WHERE usuario = ? AND id <> ?');
            $stmt->execute([$usuario, $idAlvo]);

            if ($stmt->fetch()) {
                $erro = 'Esse nome de usuário já está em uso.';
            } else {
                $funcionarioAntes = historicoBuscarRegistro($pdo, 'funcionario', $idAlvo);
                if ($senha !== '') {
                    $hash = password_hash($senha, PASSWORD_DEFAULT);
                    $pdo->prepare('UPDATE funcionarios SET nome = ?, usuario = ?, nivel = ?, senha_hash = ? WHERE id = ?')
                        ->execute([$nome, $usuario, $nivelNovo, $hash, $idAlvo]);
                } else {
                    $pdo->prepare('UPDATE funcionarios SET nome = ?, usuario = ?, nivel = ? WHERE id = ?')
                        ->execute([$nome, $usuario, $nivelNovo, $idAlvo]);
                }
                $funcionarioDepois = historicoBuscarRegistro($pdo, 'funcionario', $idAlvo);
                registrarHistorico(
                    $pdo,
                    'funcionario',
                    $idAlvo,
                    'editou',
                    historicoDescrever('funcionario', $funcionarioDepois),
                    $funcionarioAntes,
                    $funcionarioDepois,
                    $senha !== '' ? [['campo' => 'Senha', 'antes' => '', 'depois' => 'alterada']] : []
                );
                Logger::audit('funcionario_editado', [
                    'funcionario_id' => $idAlvo,
                    'usuario' => $usuario,
                    'nivel' => $nivelNovo,
                    'senha_alterada' => $senha !== '',
                ]);
                header('Location: funcionarios.php');
                exit;
            }
        }
    }

    if ($acao === 'excluir_funcionario' && $nivelLogado >= NIVEL_SUPERIOR) {
        $idAlvo = (int) ($_POST['id'] ?? 0);

        if ($idAlvo === $idLogado) {
            $erro = 'Você não pode excluir a própria conta.';
        } else {
            $funcionarioAntes = historicoBuscarRegistro($pdo, 'funcionario', $idAlvo);
            try {
                $pdo->prepare('DELETE FROM funcionarios WHERE id = ?')->execute([$idAlvo]);
                $excluiu = true;
            } catch (PDOException $e) {
                // 23000: o funcionário cadastrou reservas ou tipos de reserva (chave estrangeira). Antes isso
                // virava erro fatal e página em branco; agora explica e sugere desativar.
                if ($e->getCode() !== '23000') {
                    throw $e;
                }
                $excluiu = false;
                $erro = 'Este funcionário não pode ser excluído porque tem reservas ou tipos de reserva cadastrados no nome dele (o histórico perderia quem fez). Use o botão Desativar para tirar o acesso.';
            }
            if ($excluiu) {
                if ($funcionarioAntes !== null) {
                    registrarHistorico($pdo, 'funcionario', $idAlvo, 'excluiu', historicoDescrever('funcionario', $funcionarioAntes), $funcionarioAntes, null);
                }
                Logger::audit('funcionario_excluido', ['funcionario_id' => $idAlvo]);
                header('Location: funcionarios.php');
                exit;
            }
        }
    }

    if ($acao === 'alternar_status') {
        $idAlvo = (int) ($_POST['id'] ?? 0);

        if ($idAlvo === $idLogado) {
            $erro = 'Você não pode ativar ou desativar a própria conta.';
        } else {
            $stmt = $pdo->prepare('SELECT nivel FROM funcionarios WHERE id = ?');
            $stmt->execute([$idAlvo]);
            $alvo = $stmt->fetch();

            $podeAlterar = $alvo && ($nivelLogado >= NIVEL_SUPERIOR || (int) $alvo['nivel'] < NIVEL_GERENTE);

            if ($podeAlterar) {
                $funcionarioAntes = historicoBuscarRegistro($pdo, 'funcionario', $idAlvo);
                $pdo->prepare('UPDATE funcionarios SET ativo = NOT ativo WHERE id = ?')->execute([$idAlvo]);
                $funcionarioDepois = historicoBuscarRegistro($pdo, 'funcionario', $idAlvo);
                registrarHistorico($pdo, 'funcionario', $idAlvo, 'editou', historicoDescrever('funcionario', $funcionarioDepois), $funcionarioAntes, $funcionarioDepois);
                Logger::audit('funcionario_status_alternado', ['funcionario_id' => $idAlvo]);
            } else {
                $erro = 'Você não tem permissão para alterar este funcionário.';
            }
        }
    }
}

$funcionarios = $pdo->query('SELECT id, nome, usuario, nivel, ativo FROM funcionarios ORDER BY nivel DESC, nome')->fetchAll();

$totalFuncionarios = count($funcionarios);
$totalAtivos = 0;
foreach ($funcionarios as $funcionario) {
    if ((int) $funcionario['ativo'] === 1) {
        $totalAtivos++;
    }
}
$totalInativos = $totalFuncionarios - $totalAtivos;
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Funcionários - Churrascaria Pampulha</title>
    <link rel="stylesheet" href="style.css?v=20261201-15">
    <?php include __DIR__ . '/pwa-head.php'; ?>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
</head>
<body>
    <?php include __DIR__ . '/menu-funcionario.php'; ?>

    <section class="painel-reservas<?= temaCasaraoAtivo() ? ' painel-reservas--casarao' : '' ?>">
        <div class="container">
            <div class="panel-header">
                <div class="panel-header-icon"><i class="fa-solid fa-user-tie"></i></div>
                <div>
                    <h2>Funcionários</h2>
                    <p>Cadastre e gerencie o acesso da equipe</p>
                </div>
            </div>

            <?php if ($totalFuncionarios > 0): ?>
                <div class="stat-cards-row">
                    <div class="stat">
                        <i class="fa-solid fa-users"></i>
                        <h4><?= e((string) $totalFuncionarios) ?></h4>
                        <p>Funcionários cadastrados</p>
                    </div>
                    <div class="stat">
                        <i class="fa-solid fa-circle-check"></i>
                        <h4><?= e((string) $totalAtivos) ?></h4>
                        <p>Ativos</p>
                    </div>
                    <div class="stat">
                        <i class="fa-solid fa-ban"></i>
                        <h4><?= e((string) $totalInativos) ?></h4>
                        <p>Inativos</p>
                    </div>
                </div>
            <?php endif; ?>

            <div class="reserva-form-card">
                <div class="card-header-bar">
                    <i class="fa-solid fa-user-plus"></i>
                    <h3>Cadastrar Funcionário</h3>
                </div>
                <form method="post" action="funcionarios.php">
                    <input type="hidden" name="acao" value="criar">
                    <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                    <div class="reserva-form-grid">
                        <label class="reserva-form-label">
                            <span><i class="fa-solid fa-id-card"></i>Nome completo</span>
                            <input type="text" name="nome" placeholder="Nome completo" required>
                        </label>
                        <label class="reserva-form-label">
                            <span><i class="fa-solid fa-user"></i>Usuário de acesso</span>
                            <input type="text" name="usuario" placeholder="Usuário de acesso" required autocomplete="off">
                        </label>
                        <label class="reserva-form-label">
                            <span><i class="fa-solid fa-lock"></i>Senha</span>
                            <input type="password" name="senha" placeholder="Senha (mín. 6 caracteres)" minlength="6" required autocomplete="new-password">
                        </label>
                        <label class="reserva-form-label">
                            <span><i class="fa-solid fa-layer-group"></i>Nível de acesso</span>
                            <select name="nivel" required>
                                <option value="">Nível de acesso</option>
                                <option value="<?= NIVEL_ATENDENTE ?>">Atendente</option>
                                <?php if ($nivelLogado >= NIVEL_SUPERIOR): ?>
                                    <option value="<?= NIVEL_GERENTE ?>">Gerente</option>
                                    <option value="<?= NIVEL_SUPERIOR ?>">Nível Superior</option>
                                <?php endif; ?>
                            </select>
                        </label>
                    </div>
                    <?php if ($erro !== ''): ?>
                        <p class="login-erro"><?= e($erro) ?></p>
                    <?php endif; ?>
                    <?php if ($sucesso !== ''): ?>
                        <p class="login-sucesso"><?= e($sucesso) ?></p>
                    <?php endif; ?>
                    <button type="submit" class="btn btn-primary"><i class="fa-solid fa-user-plus"></i>Cadastrar Funcionário</button>
                </form>
            </div>

            <div class="reservas-lista-wrapper">
                <table class="reservas-tabela">
                    <thead>
                        <tr>
                            <th>Nome</th>
                            <th>Usuário</th>
                            <th>Nível</th>
                            <th>Status</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($funcionarios as $funcionario): ?>
                            <?php
                                $podeAlterarEsteAqui = (int) $funcionario['id'] !== $idLogado
                                    && ($nivelLogado >= NIVEL_SUPERIOR || (int) $funcionario['nivel'] < NIVEL_GERENTE);
                            ?>
                            <tr>
                                <td><?= e($funcionario['nome']) ?></td>
                                <td><?= e($funcionario['usuario']) ?></td>
                                <td><?= e(nomeNivel((int) $funcionario['nivel'])) ?></td>
                                <td>
                                    <?php if ((int) $funcionario['ativo'] === 1): ?>
                                        <span class="badge badge-success"><i class="fa-solid fa-circle-check"></i>Ativo</span>
                                    <?php else: ?>
                                        <span class="badge badge-danger"><i class="fa-solid fa-ban"></i>Inativo</span>
                                    <?php endif; ?>
                                </td>
                                <td class="reserva-acoes-col">
                                    <?php if ($nivelLogado >= NIVEL_SUPERIOR): ?>
                                        <button
                                            type="button"
                                            class="btn-editar-reserva"
                                            title="Editar funcionário"
                                            onclick="abrirEdicaoFuncionario(<?= e((string) $funcionario['id']) ?>, '<?= e(addslashes($funcionario['nome'])) ?>', '<?= e(addslashes($funcionario['usuario'])) ?>', <?= e((string) $funcionario['nivel']) ?>)">
                                            <i class="fa-solid fa-pen"></i>
                                        </button>
                                    <?php endif; ?>
                                    <?php if ($podeAlterarEsteAqui): ?>
                                        <form method="post" action="funcionarios.php" onsubmit="return confirm('Alterar o status deste funcionário?');">
                                            <input type="hidden" name="acao" value="alternar_status">
                                            <input type="hidden" name="id" value="<?= e((string) $funcionario['id']) ?>">
                                            <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                                            <button type="submit" class="btn-remover-reserva" title="Ativar/Desativar">
                                                <i class="fa-solid fa-power-off"></i>
                                            </button>
                                        </form>
                                    <?php endif; ?>
                                    <?php if ($nivelLogado >= NIVEL_SUPERIOR && (int) $funcionario['id'] !== $idLogado): ?>
                                        <form method="post" action="funcionarios.php" onsubmit="return confirm('Excluir o funcionário &quot;<?= e($funcionario['nome']) ?>&quot;? Essa ação não pode ser desfeita.');">
                                            <input type="hidden" name="acao" value="excluir_funcionario">
                                            <input type="hidden" name="id" value="<?= e((string) $funcionario['id']) ?>">
                                            <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                                            <button type="submit" class="btn-remover-reserva" title="Excluir funcionário">
                                                <i class="fa-solid fa-trash"></i>
                                            </button>
                                        </form>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </section>

    <?php if ($nivelLogado >= NIVEL_SUPERIOR): ?>
        <div id="modalEditarFuncionario" class="modal-overlay" onclick="if (event.target === this) fecharEdicaoFuncionario();">
            <div class="modal-card">
                <div class="card-header-bar">
                    <i class="fa-solid fa-pen"></i>
                    <h3>Editar Funcionário</h3>
                    <button type="button" class="modal-close" onclick="fecharEdicaoFuncionario()" title="Fechar"><i class="fa-solid fa-xmark"></i></button>
                </div>
                <form method="post" action="funcionarios.php">
                    <input type="hidden" name="acao" value="editar_funcionario">
                    <input type="hidden" name="id" id="editar_funcionario_id" value="">
                    <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                    <div class="reserva-form-grid">
                        <label class="reserva-form-label">
                            <span><i class="fa-solid fa-id-card"></i>Nome completo</span>
                            <input type="text" name="nome" id="editar_funcionario_nome" required>
                        </label>
                        <label class="reserva-form-label">
                            <span><i class="fa-solid fa-user"></i>Usuário de acesso</span>
                            <input type="text" name="usuario" id="editar_funcionario_usuario" required autocomplete="off">
                        </label>
                        <label class="reserva-form-label">
                            <span><i class="fa-solid fa-layer-group"></i>Nível de acesso</span>
                            <select name="nivel" id="editar_funcionario_nivel" required>
                                <option value="<?= NIVEL_ATENDENTE ?>">Atendente</option>
                                <option value="<?= NIVEL_GERENTE ?>">Gerente</option>
                                <option value="<?= NIVEL_SUPERIOR ?>">Nível Superior</option>
                            </select>
                        </label>
                        <label class="reserva-form-label">
                            <span><i class="fa-solid fa-lock"></i>Nova senha</span>
                            <input type="password" name="senha" id="editar_funcionario_senha" placeholder="Deixe em branco para não alterar" minlength="6" autocomplete="new-password">
                        </label>
                    </div>
                    <div class="modal-actions">
                        <button type="button" class="btn btn-outline" onclick="fecharEdicaoFuncionario()">Cancelar</button>
                        <button type="submit" class="btn btn-primary"><i class="fa-solid fa-floppy-disk"></i>Salvar alterações</button>
                    </div>
                </form>
            </div>
        </div>

        <script>
            function abrirEdicaoFuncionario(id, nome, usuario, nivel) {
                document.getElementById('editar_funcionario_id').value = id;
                document.getElementById('editar_funcionario_nome').value = nome;
                document.getElementById('editar_funcionario_usuario').value = usuario;
                document.getElementById('editar_funcionario_nivel').value = nivel;
                document.getElementById('editar_funcionario_senha').value = '';
                document.getElementById('modalEditarFuncionario').classList.add('aberto');
            }

            function fecharEdicaoFuncionario() {
                document.getElementById('modalEditarFuncionario').classList.remove('aberto');
            }
        </script>
    <?php endif; ?>

    <?php renderizarControleSessao(); ?>
</body>
</html>
