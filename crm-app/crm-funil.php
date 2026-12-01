<?php
// CRM: Funil de eventos e orçamentos (aniversários, confraternizações, casamentos, eventos de empresa).
// Etapas: Novo contato -> Orçamento enviado -> Negociando -> Fechado / Perdido.
// Fechar ou perder entra automaticamente nos relatórios (crm_vendas). Retornos vencidos/hoje aparecem
// no topo, no painel do dia e geram aviso push no dia (pelo cron). Regras e banco em lib/CrmFunil.php.

require __DIR__ . '/auth.php';
require __DIR__ . '/conexao.php';
require_once __DIR__ . '/lib/Crm.php';
require_once __DIR__ . '/lib/CrmTela.php';
exigirDesenvolvedor();

garantirTabelaClientes($pdo);
garantirColunaChurrascariaClientes($pdo);
garantirColunaChurrascaria($pdo);
crmGarantirTabelas($pdo);

$autor = ['id' => (int) $_SESSION['funcionario_id'], 'nome' => (string) ($_SESSION['funcionario_nome'] ?? '')];
$fonte = $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : $_GET;

$filtros = [
    'casa' => !array_key_exists('casa', $fonte) || isset($fonte['churrascaria'])
        ? nomeChurrascariaSelecionada()
        : (in_array($fonte['casa'], CHURRASCARIAS_RESERVA, true) ? $fonte['casa'] : null),
    'tipo' => array_key_exists($fonte['tipo'] ?? '', CRM_FUNIL_TIPOS) ? $fonte['tipo'] : '',
    'responsavel' => (int) ($fonte['responsavel'] ?? 0),
    'busca' => mb_substr(trim((string) ($fonte['busca'] ?? '')), 0, 80),
    'tudo' => ($fonte['tudo'] ?? '') === '1',
];

function crmFunilUrl(array $filtros, array $extra = []): string
{
    $params = [
        'casa' => (string) ($filtros['casa'] ?? ''),
        'tipo' => $filtros['tipo'],
        'responsavel' => $filtros['responsavel'] ?: null,
        'busca' => $filtros['busca'] !== '' ? $filtros['busca'] : null,
        'tudo' => $filtros['tudo'] ? '1' : null,
    ];
    foreach ($extra as $k => $v) {
        $params[$k] = $v;
    }
    $params = array_filter($params, fn ($v, $k) => $k === 'casa' || ($v !== null && $v !== ''), ARRAY_FILTER_USE_BOTH);

    return 'crm-funil.php' . ($params !== [] ? '?' . http_build_query($params) : '');
}

function crmFunilAvisar(string $tipo, string $texto, string $url): void
{
    $_SESSION['crm_aviso'] = ['tipo' => $tipo, 'texto' => $texto];
    header('Location: ' . $url);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verificarCsrf();
    $acao = (string) ($_POST['acao'] ?? '');
    $voltar = crmFunilUrl($filtros);

    if ($acao === 'salvar') {
        $id = (int) ($_POST['id'] ?? 0);
        $resultado = crmFunilSalvar($pdo, [
            'nome' => (string) ($_POST['nome'] ?? ''),
            'telefone' => (string) ($_POST['telefone'] ?? ''),
            'churrascaria' => (string) ($_POST['churrascaria'] ?? ''),
            'tipo' => (string) ($_POST['tipo_evento'] ?? 'outro'),
            'etapa' => (string) ($_POST['etapa'] ?? 'novo'),
            'motivo_perda' => (string) ($_POST['motivo_perda'] ?? ''),
            'valor' => (string) ($_POST['valor'] ?? '0'),
            'data_evento' => (string) ($_POST['data_evento'] ?? ''),
            'pessoas' => (string) ($_POST['pessoas'] ?? '0'),
            'retorno_em' => (string) ($_POST['retorno_em'] ?? ''),
            'retorno_nota' => (string) ($_POST['retorno_nota'] ?? ''),
            'observacao' => (string) ($_POST['observacao'] ?? ''),
            'responsavel_id' => (int) ($_POST['responsavel_id'] ?? 0),
        ], $autor, $id > 0 ? $id : null);

        if (!$resultado['ok']) {
            crmFunilAvisar('erro', $resultado['erro'], crmFunilUrl($filtros, $id > 0 ? ['editar' => $id] : ['novo' => 1]));
        }
        crmFunilAvisar('ok', $id > 0 ? 'Orçamento atualizado.' : 'Orçamento criado no funil.', $voltar);
    }

    if ($acao === 'mover') {
        $id = (int) ($_POST['id'] ?? 0);
        $etapa = (string) ($_POST['etapa'] ?? '');
        $motivo = (string) ($_POST['motivo_perda'] ?? '');
        $resultado = crmFunilMover($pdo, $id, $etapa, $autor, $motivo);
        crmFunilAvisar(
            $resultado['ok'] ? 'ok' : 'erro',
            $resultado['ok'] ? ($resultado['mudou'] ? 'Movido para "' . (CRM_FUNIL_ETAPAS[$etapa] ?? $etapa) . '".' : 'Sem alteração.') : $resultado['erro'],
            $voltar
        );
    }

    if ($acao === 'retorno_feito') {
        $id = (int) ($_POST['id'] ?? 0);
        $ok = crmFunilRemarcarRetorno($pdo, $id, null, $autor);
        crmFunilAvisar($ok ? 'ok' : 'erro', $ok ? 'Retorno marcado como feito.' : 'Orçamento não encontrado.', $voltar);
    }

    if ($acao === 'remarcar_retorno') {
        $id = (int) ($_POST['id'] ?? 0);
        $data = crmFunilData((string) ($_POST['retorno_em'] ?? ''));
        if ($data === null) {
            crmFunilAvisar('erro', 'Informe uma data válida para remarcar o retorno.', $voltar);
        }
        $ok = crmFunilRemarcarRetorno($pdo, $id, $data, $autor);
        crmFunilAvisar($ok ? 'ok' : 'erro', $ok ? 'Retorno remarcado para ' . crmDataCurta($data) . '.' : 'Orçamento não encontrado.', $voltar);
    }

    if ($acao === 'excluir') {
        $id = (int) ($_POST['id'] ?? 0);
        $ok = crmFunilExcluir($pdo, $id, $autor);
        crmFunilAvisar($ok ? 'ok' : 'erro', $ok ? 'Orçamento excluído.' : 'Orçamento não encontrado.', $voltar);
    }

    crmFunilAvisar('erro', 'Ação desconhecida.', $voltar);
}

$aviso = $_SESSION['crm_aviso'] ?? null;
unset($_SESSION['crm_aviso']);

$porEtapa = crmFunilListar($pdo, $filtros);
$retornos = crmFunilRetornos($pdo, $filtros['casa'], 50);
$hoje = crmHojeYmd();
$em3Dias = crmAgoraDt()->modify('+3 days')->format('Y-m-d');

$equipe = $pdo->query('SELECT id, nome FROM funcionarios WHERE ativo = 1 ORDER BY nome')->fetchAll(PDO::FETCH_ASSOC);
$casasOpcoes = ['' => 'As duas casas'] + array_combine(CHURRASCARIAS_RESERVA, CHURRASCARIAS_RESERVA);

$editarId = (int) ($_GET['editar'] ?? 0);
$editando = $editarId > 0 ? crmFunilBuscar($pdo, $editarId) : null;
$abrirForm = $editando !== null || ($_GET['novo'] ?? '') === '1';

// Totais do resumo
$abertosQtd = 0;
$abertosValor = 0.0;
$abertosPessoas = 0;
foreach (CRM_FUNIL_ETAPAS_ABERTAS as $et) {
    foreach ($porEtapa[$et] as $op) {
        $abertosQtd++;
        $abertosValor += (float) $op['valor'];
        $abertosPessoas += (int) ($op['pessoas'] ?? 0);
    }
}
$fechadosQtd = count($porEtapa['fechado']);
$fechadosValor = array_sum(array_map(fn ($o) => (float) $o['valor'], $porEtapa['fechado']));
$perdidosQtd = count($porEtapa['perdido']);

function crmFunilDinheiro(float $valor): string
{
    return 'R$ ' . number_format($valor, 2, ',', '.');
}

function crmFunilCamposFiltro(array $filtros): string
{
    return '<input type="hidden" name="casa" value="' . e((string) ($filtros['casa'] ?? '')) . '">'
        . '<input type="hidden" name="tipo" value="' . e($filtros['tipo']) . '">'
        . '<input type="hidden" name="responsavel" value="' . (int) $filtros['responsavel'] . '">'
        . '<input type="hidden" name="busca" value="' . e($filtros['busca']) . '">'
        . ($filtros['tudo'] ? '<input type="hidden" name="tudo" value="1">' : '');
}

$avisosTecnicos = crmVerAvisosTecnicos();
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>CRM: Funil de eventos - Churrascaria Pampulha</title>
    <link rel="stylesheet" href="style.css?v=<?= e(CRM_APP_VERSAO) ?>">
    <?php include __DIR__ . '/pwa-head.php'; ?>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
</head>
<body class="pagina-crm-funil">
    <?php include __DIR__ . '/menu-crm.php'; ?>

    <section class="painel-reservas<?= temaCasaraoAtivo() ? ' painel-reservas--casarao' : '' ?>">
        <div class="container crm-config crm-funil">
            <div class="crm-topo">
                <?= crmTelaNavegacao('crm-funil.php') ?>
            </div>

            <div class="panel-header">
                <div class="panel-header-icon"><i class="fa-solid fa-filter-circle-dollar"></i></div>
                <div class="crm-funil-header-texto">
                    <h2>Funil de eventos e orçamentos<?php if ($avisosTecnicos): ?> <span class="badge badge-info">Desenvolvedor</span><?php endif; ?></h2>
                    <p>Acompanhe aniversários, confraternizações e casamentos do primeiro contato até o fechamento, com lembrete de retorno.</p>
                </div>
                <div class="crm-funil-header-acao">
                    <a href="<?= e(crmFunilUrl($filtros, ['novo' => 1])) ?>#crm-funil-form" class="btn btn-primary btn-sm"><i class="fa-solid fa-plus"></i>Novo orçamento</a>
                </div>
            </div>

            <?php if ($aviso !== null): ?>
                <p class="crm-faixa crm-faixa--<?= $aviso['tipo'] === 'ok' ? 'ok' : 'erro' ?>" role="status">
                    <i class="fa-solid <?= $aviso['tipo'] === 'ok' ? 'fa-circle-check' : 'fa-triangle-exclamation' ?>"></i>
                    <span><?= e($aviso['texto']) ?></span>
                </p>
            <?php endif; ?>

            <div class="crm-cartoes-dia crm-funil-resumo">
                <div class="crm-cartao-dia">
                    <i class="fa-solid fa-handshake" aria-hidden="true"></i>
                    <strong><?= $abertosQtd ?></strong>
                    <span>em negociação · <?= e(crmFunilDinheiro($abertosValor)) ?><?= $abertosPessoas > 0 ? ' · ' . $abertosPessoas . ' pessoas' : '' ?></span>
                </div>
                <div class="crm-cartao-dia">
                    <i class="fa-solid fa-circle-check" aria-hidden="true"></i>
                    <strong><?= $fechadosQtd ?></strong>
                    <span>fechados<?= !$filtros['tudo'] ? ' (últimos ' . CRM_FUNIL_DIAS_ENCERRADOS . ' dias)' : '' ?> · <?= e(crmFunilDinheiro($fechadosValor)) ?></span>
                </div>
                <div class="crm-cartao-dia">
                    <i class="fa-solid fa-circle-xmark" aria-hidden="true"></i>
                    <strong><?= $perdidosQtd ?></strong>
                    <span>perdidos<?= !$filtros['tudo'] ? ' (últimos ' . CRM_FUNIL_DIAS_ENCERRADOS . ' dias)' : '' ?></span>
                </div>
                <div class="crm-cartao-dia<?= $retornos !== [] ? ' crm-cartao-dia--alerta' : '' ?>">
                    <i class="fa-solid fa-phone-volume" aria-hidden="true"></i>
                    <strong><?= count($retornos) ?></strong>
                    <span>retorno(s) para hoje ou atrasado(s)</span>
                </div>
            </div>

            <?php if ($retornos !== []): ?>
                <div class="reserva-form-card crm-funil-retornos">
                    <div class="card-header-bar"><i class="fa-solid fa-bell"></i><h3>Retornos para hoje e atrasados</h3></div>
                    <ul class="crm-a-confirmar-lista">
                        <?php foreach ($retornos as $ret): ?>
                            <?php $atrasado = $ret['retorno_em'] < $hoje; ?>
                            <li class="crm-funil-retorno-item<?= $atrasado ? ' is-atrasado' : '' ?>">
                                <span class="crm-selo <?= $atrasado ? 'crm-selo--vermelho' : 'crm-selo--espera' ?>">
                                    <?= $atrasado ? 'Atrasado · ' . e(crmDataCurta((string) $ret['retorno_em'])) : 'Hoje' ?>
                                </span>
                                <div class="crm-funil-retorno-info">
                                    <strong><?= e($ret['nome']) ?></strong>
                                    <span>
                                        <?= e(CRM_FUNIL_ETAPAS[$ret['etapa']] ?? $ret['etapa']) ?> · <?= e(crmFunilDescricao($ret)) ?>
                                        <?= $ret['retorno_nota'] ? ' — <em>' . e($ret['retorno_nota']) . '</em>' : '' ?>
                                    </span>
                                </div>
                                <div class="crm-funil-retorno-acoes">
                                    <?php if (!empty($ret['conversa_id'])): ?>
                                        <a class="crm-botao-mini" href="crm.php?c=<?= (int) $ret['conversa_id'] ?>"><i class="fa-solid fa-comments"></i> Conversa</a>
                                    <?php endif; ?>
                                    <form method="POST" action="crm-funil.php">
                                        <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                                        <input type="hidden" name="acao" value="retorno_feito">
                                        <input type="hidden" name="id" value="<?= (int) $ret['id'] ?>">
                                        <?= crmFunilCamposFiltro($filtros) ?>
                                        <button type="submit" class="crm-botao-mini crm-botao-mini--verde"><i class="fa-solid fa-check"></i> Feito</button>
                                    </form>
                                    <form method="POST" action="crm-funil.php">
                                        <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                                        <input type="hidden" name="acao" value="remarcar_retorno">
                                        <input type="hidden" name="id" value="<?= (int) $ret['id'] ?>">
                                        <input type="hidden" name="retorno_em" value="<?= e($em3Dias) ?>">
                                        <?= crmFunilCamposFiltro($filtros) ?>
                                        <button type="submit" class="crm-botao-mini" title="Adiar retorno em 3 dias"><i class="fa-regular fa-calendar"></i> +3 dias</button>
                                    </form>
                                    <a class="crm-botao-mini" href="<?= e(crmFunilUrl($filtros, ['editar' => (int) $ret['id']])) ?>#crm-funil-form"><i class="fa-solid fa-pen"></i> Editar</a>
                                </div>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <?php if ($abrirForm): ?>
                <div class="reserva-form-card" id="crm-funil-form">
                    <div class="card-header-bar">
                        <i class="fa-solid <?= $editando !== null ? 'fa-pen' : 'fa-circle-plus' ?>"></i>
                        <h3><?= $editando !== null ? 'Editar orçamento #' . (int) $editando['id'] : 'Novo orçamento de evento' ?></h3>
                    </div>
                    <form method="POST" action="crm-funil.php" class="crm-form">
                        <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                        <input type="hidden" name="acao" value="salvar">
                        <?php if ($editando !== null): ?><input type="hidden" name="id" value="<?= (int) $editando['id'] ?>"><?php endif; ?>
                        <?= crmFunilCamposFiltro($filtros) ?>
                        <div class="crm-form-grade crm-funil-form-grade">
                            <label class="crm-campo"><span>Nome do cliente ou empresa *</span>
                                <input type="text" name="nome" maxlength="100" required value="<?= e((string) ($editando['nome'] ?? '')) ?>" placeholder="Ex.: Maria Silva / Empresa XYZ"></label>
                            <label class="crm-campo"><span>Telefone (opcional)</span>
                                <input type="tel" name="telefone" maxlength="20" value="<?= e((string) ($editando['telefone'] ?? '')) ?>" placeholder="(31) 9XXXX-XXXX"></label>
                            <label class="crm-campo"><span>Tipo de evento</span>
                                <select name="tipo_evento">
                                    <?php foreach (CRM_FUNIL_TIPOS as $chaveTipo => $rotuloTipo): ?>
                                        <option value="<?= e($chaveTipo) ?>"<?= ($editando['tipo'] ?? 'aniversario') === $chaveTipo ? ' selected' : '' ?>><?= e($rotuloTipo) ?></option>
                                    <?php endforeach; ?>
                                </select></label>
                            <label class="crm-campo"><span>Churrascaria</span>
                                <select name="churrascaria">
                                    <option value="">A definir</option>
                                    <?php $casaForm = $editando !== null ? (string) ($editando['churrascaria'] ?? '') : (string) ($filtros['casa'] ?? ''); ?>
                                    <?php foreach (CHURRASCARIAS_RESERVA as $casaOp): ?>
                                        <option value="<?= e($casaOp) ?>"<?= $casaForm === $casaOp ? ' selected' : '' ?>><?= e($casaOp) ?></option>
                                    <?php endforeach; ?>
                                </select></label>
                            <label class="crm-campo"><span>Valor estimado (R$)</span>
                                <input type="text" name="valor" inputmode="decimal" maxlength="15" value="<?= $editando !== null && (float) $editando['valor'] > 0 ? e(number_format((float) $editando['valor'], 2, ',', '.')) : '' ?>" placeholder="0,00"></label>
                            <label class="crm-campo"><span>Data do evento</span>
                                <input type="date" name="data_evento" value="<?= e((string) ($editando['data_evento'] ?? '')) ?>"></label>
                            <label class="crm-campo"><span>Nº de pessoas</span>
                                <input type="number" name="pessoas" min="0" max="5000" value="<?= !empty($editando['pessoas']) ? (int) $editando['pessoas'] : '' ?>" placeholder="Ex.: 40"></label>
                            <label class="crm-campo"><span>Responsável</span>
                                <select name="responsavel_id">
                                    <option value="0">Sem responsável</option>
                                    <?php $respForm = $editando !== null ? (int) ($editando['responsavel_id'] ?? 0) : $autor['id']; ?>
                                    <?php foreach ($equipe as $pessoa): ?>
                                        <option value="<?= (int) $pessoa['id'] ?>"<?= $respForm === (int) $pessoa['id'] ? ' selected' : '' ?>><?= e($pessoa['nome']) ?></option>
                                    <?php endforeach; ?>
                                </select></label>
                            <label class="crm-campo"><span>Lembrete de retorno (data)</span>
                                <input type="date" name="retorno_em" value="<?= e((string) ($editando['retorno_em'] ?? '')) ?>"></label>
                            <label class="crm-campo"><span>O que fazer no retorno</span>
                                <input type="text" name="retorno_nota" maxlength="200" value="<?= e((string) ($editando['retorno_nota'] ?? '')) ?>" placeholder="Ex.: Ligar de volta dia 10 para fechar cardápio"></label>
                            <?php if ($editando === null): ?>
                                <label class="crm-campo"><span>Etapa inicial</span>
                                    <select name="etapa" id="crm-funil-etapa-inicial">
                                        <?php foreach (CRM_FUNIL_ETAPAS as $chaveEt => $rotuloEt): ?>
                                            <option value="<?= e($chaveEt) ?>"><?= e($rotuloEt) ?></option>
                                        <?php endforeach; ?>
                                    </select></label>
                                <label class="crm-campo" id="crm-funil-motivo-inicial" hidden><span>Motivo da perda</span>
                                    <select name="motivo_perda">
                                        <option value="">Escolha</option>
                                        <?php foreach (CRM_MOTIVOS_PERDA as $chaveMot => $rotuloMot): ?>
                                            <option value="<?= e($chaveMot) ?>"><?= e($rotuloMot) ?></option>
                                        <?php endforeach; ?>
                                    </select></label>
                            <?php endif; ?>
                            <label class="crm-campo crm-campo--largo"><span>Observações (cardápio pedido, bebidas, decoração...)</span>
                                <textarea name="observacao" rows="2" maxlength="2000"><?= e((string) ($editando['observacao'] ?? '')) ?></textarea></label>
                        </div>
                        <div class="crm-botoes">
                            <button type="submit" class="btn btn-primary btn-sm"><i class="fa-solid fa-floppy-disk"></i><?= $editando !== null ? 'Salvar alterações' : 'Criar orçamento' ?></button>
                            <a href="<?= e(crmFunilUrl($filtros)) ?>" class="btn btn-outline btn-sm">Cancelar</a>
                        </div>
                    </form>
                </div>
            <?php endif; ?>

            <div class="reserva-form-card">
                <form method="GET" action="crm-funil.php" class="crm-form--linha crm-envios-filtros">
                    <label class="crm-campo"><span>Buscar</span>
                        <input type="search" name="busca" value="<?= e($filtros['busca']) ?>" placeholder="Nome, telefone ou observação"></label>
                    <label class="crm-campo"><span>Casa</span>
                        <select name="casa" onchange="this.form.submit()">
                            <?php foreach ($casasOpcoes as $valorCasa => $rotuloCasa): ?>
                                <option value="<?= e($valorCasa) ?>"<?= (string) ($filtros['casa'] ?? '') === (string) $valorCasa ? ' selected' : '' ?>><?= e($rotuloCasa) ?></option>
                            <?php endforeach; ?>
                        </select></label>
                    <label class="crm-campo"><span>Tipo</span>
                        <select name="tipo" onchange="this.form.submit()">
                            <option value="">Todos os tipos</option>
                            <?php foreach (CRM_FUNIL_TIPOS as $chaveTipo => $rotuloTipo): ?>
                                <option value="<?= e($chaveTipo) ?>"<?= $filtros['tipo'] === $chaveTipo ? ' selected' : '' ?>><?= e($rotuloTipo) ?></option>
                            <?php endforeach; ?>
                        </select></label>
                    <label class="crm-campo"><span>Responsável</span>
                        <select name="responsavel" onchange="this.form.submit()">
                            <option value="0">Todos</option>
                            <?php foreach ($equipe as $pessoa): ?>
                                <option value="<?= (int) $pessoa['id'] ?>"<?= $filtros['responsavel'] === (int) $pessoa['id'] ? ' selected' : '' ?>><?= e($pessoa['nome']) ?></option>
                            <?php endforeach; ?>
                        </select></label>
                    <label class="crm-check crm-check--filtro">
                        <input type="checkbox" name="tudo" value="1"<?= $filtros['tudo'] ? ' checked' : '' ?> onchange="this.form.submit()">
                        <span>Mostrar encerrados antigos</span>
                    </label>
                    <button type="submit" class="btn btn-outline btn-sm"><i class="fa-solid fa-magnifying-glass"></i>Filtrar</button>
                </form>
            </div>

            <div class="crm-funil-quadro" aria-label="Etapas do funil">
                <?php foreach (CRM_FUNIL_ETAPAS as $chaveEtapa => $rotuloEtapa): ?>
                    <?php
                    $listaEtapa = $porEtapa[$chaveEtapa];
                    $somaEtapa = array_sum(array_map(fn ($o) => (float) $o['valor'], $listaEtapa));
                    ?>
                    <section class="crm-funil-coluna crm-funil-coluna--<?= e($chaveEtapa) ?>" aria-label="<?= e($rotuloEtapa) ?>">
                        <header class="crm-funil-coluna-topo">
                            <div>
                                <h3><?= e($rotuloEtapa) ?></h3>
                                <span class="crm-ajuda"><?= count($listaEtapa) ?><?= $somaEtapa > 0 ? ' · ' . e(crmFunilDinheiro($somaEtapa)) : '' ?></span>
                            </div>
                            <span class="crm-funil-badge"><?= count($listaEtapa) ?></span>
                        </header>
                        <div class="crm-funil-cards">
                            <?php if ($listaEtapa === []): ?>
                                <p class="crm-vazio crm-funil-vazio">Nenhum orçamento aqui.</p>
                            <?php else: ?>
                                <?php foreach ($listaEtapa as $op): ?>
                                    <?php
                                    $retornoAtrasado = !empty($op['retorno_em']) && $op['retorno_em'] < $hoje;
                                    $retornoHoje = !empty($op['retorno_em']) && $op['retorno_em'] === $hoje;
                                    ?>
                                    <article class="crm-funil-card<?= $retornoAtrasado ? ' is-atrasado' : ($retornoHoje ? ' is-hoje' : '') ?>">
                                        <div class="crm-funil-card-topo">
                                            <strong><?= e($op['nome']) ?></strong>
                                            <span class="crm-selo crm-selo--azul"><?= e(CRM_FUNIL_TIPOS[$op['tipo']] ?? 'Evento') ?></span>
                                        </div>
                                        <div class="crm-funil-card-meta">
                                            <?php if ((float) $op['valor'] > 0): ?>
                                                <span class="crm-funil-valor"><?= e(crmFunilDinheiro((float) $op['valor'])) ?></span>
                                            <?php endif; ?>
                                            <?php if (!empty($op['data_evento'])): ?>
                                                <span><i class="fa-regular fa-calendar" aria-hidden="true"></i> <?= e(crmDataCurta((string) $op['data_evento'])) ?></span>
                                            <?php endif; ?>
                                            <?php if (!empty($op['pessoas'])): ?>
                                                <span><i class="fa-solid fa-users" aria-hidden="true"></i> <?= (int) $op['pessoas'] ?> p.</span>
                                            <?php endif; ?>
                                            <?php if (!empty($op['churrascaria'])): ?>
                                                <span><i class="fa-solid fa-location-dot" aria-hidden="true"></i> <?= e($op['churrascaria']) ?></span>
                                            <?php endif; ?>
                                        </div>
                                        <?php if (!empty($op['retorno_em']) && in_array($chaveEtapa, CRM_FUNIL_ETAPAS_ABERTAS, true)): ?>
                                            <div class="crm-funil-retorno-selo<?= $retornoAtrasado ? ' is-atrasado' : ($retornoHoje ? ' is-hoje' : '') ?>">
                                                <i class="fa-solid fa-bell" aria-hidden="true"></i>
                                                <span>Retorno <?= $retornoHoje ? 'hoje' : ($retornoAtrasado ? 'atrasado (' . e(crmDataCurta((string) $op['retorno_em'])) . ')' : e(crmDataCurta((string) $op['retorno_em']))) ?><?= $op['retorno_nota'] ? ': ' . e($op['retorno_nota']) : '' ?></span>
                                            </div>
                                        <?php endif; ?>
                                        <?php if ($chaveEtapa === 'perdido' && !empty($op['motivo_perda'])): ?>
                                            <div class="crm-ajuda"><i class="fa-solid fa-circle-info" aria-hidden="true"></i> Motivo: <?= e(CRM_MOTIVOS_PERDA[$op['motivo_perda']] ?? $op['motivo_perda']) ?></div>
                                        <?php endif; ?>
                                        <?php if (!empty($op['observacao'])): ?>
                                            <p class="crm-funil-obs"><?= e(mb_strimwidth((string) $op['observacao'], 0, 140, '…')) ?></p>
                                        <?php endif; ?>
                                        <?php if (!empty($op['responsavel_nome'])): ?>
                                            <div class="crm-ajuda"><i class="fa-solid fa-headset" aria-hidden="true"></i> <?= e($op['responsavel_nome']) ?></div>
                                        <?php endif; ?>

                                        <form method="POST" action="crm-funil.php" class="crm-funil-mover">
                                            <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                                            <input type="hidden" name="acao" value="mover">
                                            <input type="hidden" name="id" value="<?= (int) $op['id'] ?>">
                                            <?= crmFunilCamposFiltro($filtros) ?>
                                            <select name="etapa" class="crm-funil-select-etapa" aria-label="Mover etapa">
                                                <?php foreach (CRM_FUNIL_ETAPAS as $etOp => $rotOp): ?>
                                                    <option value="<?= e($etOp) ?>"<?= $etOp === $chaveEtapa ? ' selected' : '' ?>><?= e($rotOp) ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                            <select name="motivo_perda" class="crm-funil-select-motivo" aria-label="Motivo da perda" hidden>
                                                <option value="">Motivo da perda…</option>
                                                <?php foreach (CRM_MOTIVOS_PERDA as $mChave => $mRotulo): ?>
                                                    <option value="<?= e($mChave) ?>"><?= e($mRotulo) ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                            <button type="submit" class="crm-botao-mini" title="Mover para a etapa escolhida"><i class="fa-solid fa-arrow-right"></i></button>
                                        </form>

                                        <div class="crm-funil-card-acoes">
                                            <?php if (!empty($op['conversa_id'])): ?>
                                                <a class="crm-botao-mini" href="crm.php?c=<?= (int) $op['conversa_id'] ?>"><i class="fa-solid fa-comments"></i> Conversa</a>
                                            <?php elseif (!empty($op['telefone'])): ?>
                                                <a class="crm-botao-mini" href="crm.php?<?= e(http_build_query(['busca' => $op['telefone']])) ?>" title="Procurar conversa deste telefone"><i class="fa-brands fa-whatsapp"></i> Buscar chat</a>
                                            <?php endif; ?>
                                            <a class="crm-botao-mini" href="<?= e(crmFunilUrl($filtros, ['editar' => (int) $op['id']])) ?>#crm-funil-form"><i class="fa-solid fa-pen"></i> Editar</a>
                                            <form method="POST" action="crm-funil.php" onsubmit="return confirm('Excluir o orçamento de &quot;<?= e($op['nome']) ?>&quot;?')">
                                                <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                                                <input type="hidden" name="acao" value="excluir">
                                                <input type="hidden" name="id" value="<?= (int) $op['id'] ?>">
                                                <?= crmFunilCamposFiltro($filtros) ?>
                                                <button type="submit" class="crm-botao-mini crm-botao-mini--vermelho" title="Excluir orçamento"><i class="fa-solid fa-trash-can"></i></button>
                                            </form>
                                        </div>
                                    </article>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                    </section>
                <?php endforeach; ?>
            </div>
        </div>
    </section>

    <script>
    (function () {
        var etapaIni = document.getElementById('crm-funil-etapa-inicial');
        var motivoIni = document.getElementById('crm-funil-motivo-inicial');
        if (etapaIni && motivoIni) {
            var syncIni = function () {
                var perdido = etapaIni.value === 'perdido';
                motivoIni.hidden = !perdido;
                motivoIni.querySelector('select').required = perdido;
            };
            etapaIni.addEventListener('change', syncIni);
            syncIni();
        }
        document.querySelectorAll('.crm-funil-mover').forEach(function (form) {
            var selEtapa = form.querySelector('.crm-funil-select-etapa');
            var selMotivo = form.querySelector('.crm-funil-select-motivo');
            if (!selEtapa || !selMotivo) return;
            selEtapa.addEventListener('change', function () {
                var perdido = selEtapa.value === 'perdido';
                selMotivo.hidden = !perdido;
                selMotivo.required = perdido;
            });
        });
    })();
    </script>
    <?php renderizarControleSessao(); ?>
</body>
</html>
