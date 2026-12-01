<?php
// Limpeza do cadastro de clientes:
// 1. Juntar clientes duplicados com o mesmo telefone (diferença de pontuação, 9º dígito ou DDI 55),
//    transferindo conversas do CRM, orçamentos do funil, envios e padronizando o telefone das reservas.
// 2. Corrigir clientes cadastrados com o telefone no lugar do nome (ex.: "31 994504084"), com sugestão
//    de nome tirada das conversas do CRM ou das reservas.
// Acesso: Gerente ou superior (mesmo nível da exclusão de clientes). Regras em lib/CrmClientes.php.

require __DIR__ . '/auth.php';
require __DIR__ . '/conexao.php';
require_once __DIR__ . '/lib/Crm.php';
exigirNivel(NIVEL_GERENTE);

garantirTabelaClientes($pdo);
garantirColunaChurrascariaClientes($pdo);
garantirColunaChurrascaria($pdo);
crmGarantirTabelas($pdo);

$autor = ['id' => (int) $_SESSION['funcionario_id'], 'nome' => (string) ($_SESSION['funcionario_nome'] ?? '')];
$mostrarIgnorados = ($_GET['ignorados'] ?? $_POST['ignorados'] ?? '') === '1';

function clientesDupAvisar(string $tipo, string $texto, bool $mostrarIgnorados = false): void
{
    $_SESSION['crm_aviso'] = ['tipo' => $tipo, 'texto' => $texto];
    header('Location: clientes-duplicados.php' . ($mostrarIgnorados ? '?ignorados=1' : ''));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verificarCsrf();
    $acao = (string) ($_POST['acao'] ?? '');

    if ($acao === 'juntar') {
        $manterId = (int) ($_POST['manter_id'] ?? 0);
        $todosIds = array_map('intval', (array) ($_POST['grupo_ids'] ?? []));
        $removerIds = array_values(array_filter($todosIds, fn ($id) => $id > 0 && $id !== $manterId));
        $resultado = crmJuntarClientes($pdo, $manterId, $removerIds, [
            'nome' => (string) ($_POST['nome'] ?? ''),
            'telefone' => (string) ($_POST['telefone'] ?? ''),
            'churrascaria' => (string) ($_POST['churrascaria'] ?? ''),
            'data_nascimento' => (string) ($_POST['data_nascimento'] ?? ''),
        ], $autor);
        clientesDupAvisar(
            $resultado['ok'] ? 'ok' : 'erro',
            $resultado['ok'] ? 'Clientes mesclados: ' . $resultado['removidos'] . ' registro(s) duplicado(s) removido(s) sem perder histórico.' : $resultado['erro'],
            $mostrarIgnorados
        );
    }

    if ($acao === 'ignorar' || $acao === 'designorar') {
        crmDuplicadosMarcarIgnorado($pdo, (string) ($_POST['chave'] ?? ''), $acao === 'ignorar');
        clientesDupAvisar('ok', $acao === 'ignorar' ? 'Grupo marcado como "não são a mesma pessoa".' : 'Grupo voltou para a lista de duplicados.', $mostrarIgnorados);
    }

    if ($acao === 'corrigir_nome') {
        $resultado = crmCorrigirNomeCliente($pdo, (int) ($_POST['cliente_id'] ?? 0), (string) ($_POST['nome'] ?? ''), $autor);
        clientesDupAvisar($resultado['ok'] ? 'ok' : 'erro', $resultado['ok'] ? 'Nome do cliente atualizado.' : $resultado['erro'], $mostrarIgnorados);
    }

    clientesDupAvisar('erro', 'Ação desconhecida.', $mostrarIgnorados);
}

$aviso = $_SESSION['crm_aviso'] ?? null;
unset($_SESSION['crm_aviso']);

$grupos = crmClientesDuplicados($pdo, $mostrarIgnorados);
$ignoradosQtd = count(crmDuplicadosIgnorados($pdo));
$nomesTelefone = crmClientesNomeTelefone($pdo);
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Limpar clientes duplicados - Churrascaria Pampulha</title>
    <link rel="stylesheet" href="style.css?v=<?= e(CRM_APP_VERSAO) ?>">
    <?php include __DIR__ . '/pwa-head.php'; ?>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
</head>
<body>
    <?php include __DIR__ . '/menu-crm.php'; ?>

    <section class="painel-reservas<?= temaCasaraoAtivo() ? ' painel-reservas--casarao' : '' ?>">
        <div class="container crm-config">
            <div class="panel-header">
                <div class="panel-header-icon"><i class="fa-solid fa-people-arrows"></i></div>
                <div class="crm-funil-header-texto">
                    <h2>Limpar clientes duplicados</h2>
                    <p>Junte cadastros repetidos com o mesmo telefone e corrija clientes salvos com o telefone no lugar do nome.</p>
                </div>
                <div class="crm-funil-header-acao">
                    <a href="clientes.php" class="btn btn-outline btn-sm"><i class="fa-solid fa-arrow-left"></i>Voltar para Clientes</a>
                </div>
            </div>

            <?php if ($aviso !== null): ?>
                <p class="crm-faixa crm-faixa--<?= $aviso['tipo'] === 'ok' ? 'ok' : 'erro' ?>" role="status">
                    <i class="fa-solid <?= $aviso['tipo'] === 'ok' ? 'fa-circle-check' : 'fa-triangle-exclamation' ?>"></i>
                    <span><?= e($aviso['texto']) ?></span>
                </p>
            <?php endif; ?>

            <div class="reserva-form-card" id="duplicados">
                <div class="card-header-bar"><i class="fa-solid fa-clone"></i><h3>Telefones duplicados (<?= count($grupos) ?> grupo(s))</h3></div>
                <p class="crm-ajuda">
                    Compara DDD + 8 últimos dígitos (pega diferença de traço, parêntese, código 55 e nono dígito).
                    Ao juntar, todas as conversas do CRM, orçamentos e reservas passam para o cadastro principal e a data de nascimento é preservada.
                    <?php if ($ignoradosQtd > 0): ?>
                        · <a href="clientes-duplicados.php<?= $mostrarIgnorados ? '' : '?ignorados=1' ?>"><?= $mostrarIgnorados ? 'Esconder grupos ignorados' : 'Mostrar ' . $ignoradosQtd . ' grupo(s) ignorado(s)' ?></a>
                    <?php endif; ?>
                </p>

                <?php if ($grupos === []): ?>
                    <p class="crm-vazio">Nenhum cliente duplicado encontrado. Cadastro limpo!</p>
                <?php else: ?>
                    <div class="crm-dup-grupos">
                        <?php foreach ($grupos as $grupo): ?>
                            <div class="crm-dup-grupo<?= $grupo['ignorado'] ? ' is-ignorado' : '' ?>">
                                <form method="POST" action="clientes-duplicados.php" class="crm-form">
                                    <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                                    <input type="hidden" name="acao" value="juntar">
                                    <?php if ($mostrarIgnorados): ?><input type="hidden" name="ignorados" value="1"><?php endif; ?>

                                    <div class="crm-tabela-rolagem">
                                        <table class="crm-tabela">
                                            <thead><tr><th>Principal</th><th>Nome</th><th>Telefone</th><th>Casa</th><th>Nascimento</th><th>Uso</th></tr></thead>
                                            <tbody>
                                                <?php foreach ($grupo['itens'] as $item): ?>
                                                    <?php $selecionado = (int) $item['id'] === (int) $grupo['sugestao_id']; ?>
                                                    <tr>
                                                        <td>
                                                            <input type="hidden" name="grupo_ids[]" value="<?= (int) $item['id'] ?>">
                                                            <label class="crm-check">
                                                                <input type="radio" name="manter_id" value="<?= (int) $item['id'] ?>"<?= $selecionado ? ' checked' : '' ?>>
                                                                <span>#<?= (int) $item['id'] ?></span>
                                                            </label>
                                                        </td>
                                                        <td>
                                                            <strong><?= e($item['nome']) ?></strong>
                                                            <?php if ($item['nome_eh_telefone']): ?><span class="crm-selo crm-selo--ambar">nome parece telefone</span><?php endif; ?>
                                                        </td>
                                                        <td><?= e($item['telefone']) ?></td>
                                                        <td><?= e((string) ($item['churrascaria'] ?? '---')) ?></td>
                                                        <td><?= !empty($item['data_nascimento']) ? e(date('d/m/Y', strtotime($item['data_nascimento']))) : '---' ?></td>
                                                        <td class="crm-ajuda">
                                                            <?= (int) $item['reservas'] ?> res. · <?= (int) $item['conversas'] ?> chat(s)<?= $item['oportunidades'] > 0 ? ' · ' . (int) $item['oportunidades'] . ' orç.' : '' ?>
                                                        </td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            </tbody>
                                        </table>
                                    </div>

                                    <div class="crm-form-grade crm-dup-campos">
                                        <label class="crm-campo"><span>Nome final</span>
                                            <input type="text" name="nome" maxlength="100" required value="<?= e($grupo['sugestao_nome']) ?>"></label>
                                        <label class="crm-campo"><span>Telefone final</span>
                                            <input type="tel" name="telefone" maxlength="20" required value="<?= e($grupo['sugestao_telefone']) ?>"></label>
                                        <label class="crm-campo"><span>Churrascaria</span>
                                            <select name="churrascaria">
                                                <?php
                                                $casaPrincipal = $grupo['itens'][0]['churrascaria'] ?? CHURRASCARIA_PADRAO;
                                                foreach ($grupo['itens'] as $it) {
                                                    if ((int) $it['id'] === (int) $grupo['sugestao_id'] && !empty($it['churrascaria'])) {
                                                        $casaPrincipal = $it['churrascaria'];
                                                    }
                                                }
                                                ?>
                                                <?php foreach (CHURRASCARIAS_RESERVA as $casaOp): ?>
                                                    <option value="<?= e($casaOp) ?>"<?= $casaPrincipal === $casaOp ? ' selected' : '' ?>><?= e($casaOp) ?></option>
                                                <?php endforeach; ?>
                                            </select></label>
                                        <label class="crm-campo"><span>Data de nascimento</span>
                                            <input type="date" name="data_nascimento" value="<?= e((string) ($grupo['sugestao_nascimento'] ?? '')) ?>"></label>
                                    </div>

                                    <div class="crm-botoes">
                                        <button type="submit" class="btn btn-primary btn-sm" onclick="return confirm('Juntar estes <?= count($grupo['itens']) ?> cadastros num só? O histórico de reservas e conversas será mantido.')">
                                            <i class="fa-solid fa-compress"></i>Juntar num só cadastro
                                        </button>
                                    </div>
                                </form>

                                <form method="POST" action="clientes-duplicados.php" class="crm-dup-ignorar">
                                    <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                                    <input type="hidden" name="acao" value="<?= $grupo['ignorado'] ? 'designorar' : 'ignorar' ?>">
                                    <input type="hidden" name="chave" value="<?= e($grupo['chave']) ?>">
                                    <?php if ($mostrarIgnorados): ?><input type="hidden" name="ignorados" value="1"><?php endif; ?>
                                    <button type="submit" class="crm-link-botao">
                                        <?= $grupo['ignorado'] ? 'Voltar para duplicados' : 'Não são a mesma pessoa (ignorar)' ?>
                                    </button>
                                </form>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>

            <div class="reserva-form-card" id="nome-telefone">
                <div class="card-header-bar"><i class="fa-solid fa-phone-slash"></i><h3>Clientes com o telefone no lugar do nome (<?= count($nomesTelefone) ?>)</h3></div>
                <p class="crm-ajuda">Cadastros cujo nome é só número (ex.: "31 994504084"). Quando existe um nome real nas conversas do CRM ou nas reservas com o mesmo telefone, ele já vem sugerido.</p>

                <?php if ($nomesTelefone === []): ?>
                    <p class="crm-vazio">Nenhum cliente com telefone no lugar do nome.</p>
                <?php else: ?>
                    <div class="crm-tabela-rolagem">
                        <table class="crm-tabela">
                            <thead><tr><th>Nome atual</th><th>Telefone</th><th>Casa</th><th>Novo nome</th></tr></thead>
                            <tbody>
                                <?php foreach ($nomesTelefone as $cli): ?>
                                    <tr>
                                        <td><span class="crm-selo crm-selo--ambar"><?= e($cli['nome']) ?></span></td>
                                        <td><?= e($cli['telefone']) ?></td>
                                        <td><?= e((string) ($cli['churrascaria'] ?? '---')) ?></td>
                                        <td>
                                            <form method="POST" action="clientes-duplicados.php" class="crm-form--linha">
                                                <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                                                <input type="hidden" name="acao" value="corrigir_nome">
                                                <input type="hidden" name="cliente_id" value="<?= (int) $cli['id'] ?>">
                                                <input type="text" name="nome" maxlength="100" required value="<?= e($cli['sugestao_nome']) ?>" placeholder="Digite o nome real">
                                                <button type="submit" class="btn btn-primary btn-sm"><i class="fa-solid fa-check"></i>Salvar</button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </section>

    <?php renderizarControleSessao(); ?>
</body>
</html>
