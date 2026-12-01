<?php
// CRM: envios em lote pelo WhatsApp (só o desenvolvedor nesta fase).
// Abas: Lembretes (reservas de um dia, com os botões Confirmar/Cancelar do modelo), Aniversariantes,
// Campanha (público montado com os clientes e as reservas) e Histórico. Tudo por modelo aprovado.
// O navegador cria o lote (POST criar_lote) e chama "processar" em sequência, com barra de progresso
// (crm-envios.js). Se a página for fechada no meio, o resto sai pelo cron ou pelo "Continuar" do histórico.
// Regras e banco em lib/CrmEnvios.php.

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
$ajax = ($_SERVER['HTTP_X_CRM_AJAX'] ?? '') === '1';

$abas = [
    'lembretes' => ['fa-bell', 'Lembretes de reserva'],
    'aniversariantes' => ['fa-cake-candles', 'Aniversariantes'],
    'pesquisa' => ['fa-star', 'Pesquisa de satisfação'],
    'retorno' => ['fa-user-clock', 'Quem sumiu'],
    'campanha' => ['fa-bullhorn', 'Campanha'],
    'historico' => ['fa-clock-rotate-left', 'Histórico'],
];
$fonte = $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : $_GET;
$aba = array_key_exists($fonte['aba'] ?? '', $abas) ? $fonte['aba'] : 'lembretes';

function crmEnviosResponder(bool $ok, ?string $mensagem, string $url, bool $ajax, array $extra = []): void
{
    if ($ajax) {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode(array_merge(['ok' => $ok, 'mensagem' => $mensagem], $extra), JSON_UNESCAPED_UNICODE);
        exit;
    }
    if ($mensagem !== null) {
        $_SESSION['crm_aviso'] = ['tipo' => $ok ? 'ok' : 'erro', 'texto' => $mensagem];
    }
    header('Location: ' . $url);
    exit;
}

function crmCasaFiltro($valor): ?string
{
    return in_array($valor, CHURRASCARIAS_RESERVA, true) ? $valor : null;
}

function crmDataFiltro($valor, string $padrao): string
{
    $valor = is_string($valor) ? $valor : '';
    $data = DateTime::createFromFormat('!Y-m-d', $valor);

    return $data && $data->format('Y-m-d') === $valor ? $valor : $padrao;
}

/** Filtros da aba (vêm do GET na tela e do POST ao criar o lote, para refazer a mesma lista no servidor). */
function crmFiltrosEnvio(array $fonte, PDO $pdo): array
{
    $amanha = crmAgoraDt()->modify('+1 day')->format('Y-m-d');
    $ontem = crmAgoraDt()->modify('-1 day')->format('Y-m-d');
    $hoje = crmHojeYmd();
    $diasRetornoPadrao = max(7, min(3650, (int) (crmAjuste($pdo, 'retorno_dias') ?: 90)));

    return [
        'data' => crmDataFiltro($fonte['data'] ?? '', $amanha),
        'data_pesquisa' => crmDataFiltro($fonte['data_pesquisa'] ?? '', $ontem),
        // Sem ?casa= (ou ao trocar a casa no menu, ?churrascaria=), vale a casa escolhida no topo;
        // ?casa= vazio é "as duas casas".
        'casa' => !array_key_exists('casa', $fonte) || isset($fonte['churrascaria'])
            ? nomeChurrascariaSelecionada()
            : crmCasaFiltro($fonte['casa']),
        'pendentes' => ($fonte['pendentes'] ?? '1') === '1',
        'periodo' => in_array($fonte['periodo'] ?? '', ['hoje', 'semana', 'mes'], true) ? $fonte['periodo'] : 'semana',
        'mes' => max(1, min(12, (int) ($fonte['mes'] ?? crmAgoraDt()->format('n')))),
        'publico' => array_key_exists($fonte['publico'] ?? '', CRM_PUBLICOS_CAMPANHA) ? $fonte['publico'] : 'todos',
        'dias' => max(7, min(3650, (int) ($fonte['dias'] ?? $diasRetornoPadrao))),
        'nunca' => ($fonte['nunca'] ?? '') === '1',
        'de' => crmDataFiltro($fonte['de'] ?? '', crmAgoraDt()->modify('-30 days')->format('Y-m-d')),
        'ate' => crmDataFiltro($fonte['ate'] ?? '', $hoje),
        'data_reserva' => crmDataFiltro($fonte['data_reserva'] ?? '', $hoje),
        'filtro_pesquisa' => in_array($fonte['filtro_pesquisa'] ?? '', ['alertas', 'todas', 'baixas', 'respondidas'], true) ? $fonte['filtro_pesquisa'] : 'todas',
        'modelo' => (int) ($fonte['modelo'] ?? 0),
        'fixos' => array_map(fn ($v) => crmVariavelTemplate((string) $v), array_slice((array) ($fonte['fixos'] ?? []), 0, 10, true)),
        'nome_campanha' => mb_substr(trim((string) ($fonte['nome_campanha'] ?? '')), 0, 120),
    ];
}

/** Destinatários da aba, com os filtros. */
function crmDestinosDaAba(PDO $pdo, string $aba, array $filtros): array
{
    if ($aba === 'lembretes') {
        return crmDestinosLembrete($pdo, $filtros['data'], $filtros['casa'], $filtros['pendentes']);
    }
    if ($aba === 'aniversariantes') {
        return crmDestinosAniversario($pdo, $filtros['periodo'], $filtros['mes'], $filtros['casa']);
    }
    if ($aba === 'pesquisa') {
        return crmDestinosPesquisa($pdo, $filtros['data_pesquisa'], $filtros['casa']);
    }
    if ($aba === 'retorno') {
        return crmDestinosRetorno($pdo, $filtros['dias'], $filtros['casa'], $filtros['nunca']);
    }

    return crmDestinosCampanha($pdo, [
        'publico' => $filtros['publico'],
        'casa' => $filtros['casa'],
        'mes' => $filtros['mes'],
        'dias' => $filtros['dias'],
        'nunca' => $filtros['nunca'],
        'de' => $filtros['de'],
        'ate' => $filtros['ate'],
        'data' => $filtros['data_reserva'],
    ]);
}

$filtros = crmFiltrosEnvio($fonte, $pdo);

// ── Ações ───────────────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verificarCsrf();
    $acao = (string) ($_POST['acao'] ?? '');
    $loteId = (int) ($_POST['lote_id'] ?? 0);

    if ($acao === 'criar_lote') {
        $voltar = 'crm-envios.php?' . http_build_query(['aba' => $aba, 'casa' => (string) $filtros['casa']] + array_filter([
            'data' => $filtros['data'], 'periodo' => $filtros['periodo'], 'modelo' => $filtros['modelo'],
        ]));
        $template = crmBuscarTemplate($pdo, $filtros['modelo']);
        if ($template === null || $template['status'] !== 'APPROVED' || empty($template['suportado'])) {
            crmEnviosResponder(false, 'Escolha um modelo aprovado.', $voltar, $ajax);
        }
        foreach (crmMapaVariaveis($template) as $item) {
            if ($item['fonte'] === '') {
                crmEnviosResponder(false, 'Diga de onde vem cada variável do modelo "' . $template['nome'] . '" em Ajustes do CRM > Modelos.', $voltar, $ajax);
            }
        }

        $destinos = crmDestinosDaAba($pdo, $aba, $filtros);
        if ($aba === 'campanha') {
            if (($_POST['confirmado'] ?? '') !== '1') {
                crmEnviosResponder(false, 'Marque a confirmação do envio.', $voltar, $ajax);
            }
            // Na campanha não há escolha linha a linha: quem tem aviso (ex.: telefone fixo) fica de fora.
            $destinos = crmSomenteSemAviso($destinos);
            $tipo = 'campanha';
            $descricao = $filtros['nome_campanha'] !== '' ? $filtros['nome_campanha'] : 'Campanha: ' . mb_strtolower(CRM_PUBLICOS_CAMPANHA[$filtros['publico']]);
        } else {
            $ids = array_flip(array_map('intval', (array) ($_POST['ids'] ?? [])));
            $destinos = array_values(array_filter($destinos, fn ($destino) => $destino['id'] !== null && isset($ids[$destino['id']])));
            if ($aba === 'lembretes') {
                $tipo = 'lembrete';
                $descricao = 'Lembretes das reservas de ' . crmDataCurta($filtros['data']) . ($filtros['casa'] !== null ? ' · ' . $filtros['casa'] : '');
            } elseif ($aba === 'aniversariantes') {
                $tipo = 'aniversario';
                $descricao = 'Parabéns: ' . ['hoje' => 'aniversariantes de hoje', 'semana' => 'aniversariantes da semana', 'mes' => 'aniversariantes de ' . CRM_MESES[$filtros['mes']]][$filtros['periodo']];
            } elseif ($aba === 'pesquisa') {
                $tipo = 'pesquisa';
                $descricao = 'Pesquisa de satisfação das reservas de ' . crmDataCurta($filtros['data_pesquisa']) . ($filtros['casa'] !== null ? ' · ' . $filtros['casa'] : '');
            } else {
                $tipo = 'retorno';
                $descricao = 'Campanha de retorno: sem reserva há mais de ' . $filtros['dias'] . ' dias' . ($filtros['casa'] !== null ? ' · ' . $filtros['casa'] : '');
            }
        }

        $lote = crmCriarLote($pdo, $tipo, $descricao, $template, $destinos, $autor, false, $filtros['fixos']);
        if (!$lote['ok']) {
            crmEnviosResponder(false, $lote['erro'], $voltar, $ajax);
        }
        $aviso = $lote['total'] . ' mensagem(ns) na fila' . crmTextoPulados($lote['pulados']) . '.';
        if (!$ajax) {
            crmProcessarEnvios($pdo, (int) $lote['lote_id'], 10, 20.0);
        }
        crmEnviosResponder(true, $aviso, 'crm-envios.php?aba=historico&lote=' . (int) $lote['lote_id'], $ajax, [
            'lote_id' => (int) $lote['lote_id'],
            'total' => $lote['total'],
        ]);
    }

    $voltarHistorico = 'crm-envios.php?aba=historico&lote=' . $loteId;

    if ($acao === 'processar') {
        $resultado = crmProcessarEnvios($pdo, $loteId, 8, 12.0);
        $resumo = crmResumoLote($pdo, $loteId);
        crmEnviosResponder(true, null, $voltarHistorico, $ajax, $resultado + ['resumo' => $resumo]);
    }

    if ($acao === 'reenviar_falhas') {
        // Volta para a fila só o que falhou (não o que foi ignorado por descadastro).
        $stmt = $pdo->prepare(
            "UPDATE crm_envios SET status = 'pendente', erro = NULL, tentado_em = NULL WHERE lote_id = ? AND status = 'falhou'"
        );
        $stmt->execute([$loteId]);
        $quantidade = $stmt->rowCount();
        if (!$ajax) {
            crmProcessarEnvios($pdo, $loteId, 10, 20.0);
        }
        crmEnviosResponder($quantidade > 0, $quantidade > 0 ? $quantidade . ' envio(s) de volta na fila.' : 'Nada para reenviar.', $voltarHistorico, $ajax, ['lote_id' => $loteId]);
    }

    if ($acao === 'cancelar_fila') {
        $stmt = $pdo->prepare("UPDATE crm_envios SET status = 'ignorado', erro = ? WHERE lote_id = ? AND status = 'pendente'");
        $stmt->execute(['Cancelado por ' . $autor['nome'] . ' antes de sair.', $loteId]);
        Logger::audit('crm_lote_cancelado', ['lote_id' => $loteId, 'cancelados' => $stmt->rowCount()]);
        crmEnviosResponder(true, $stmt->rowCount() . ' envio(s) tirado(s) da fila.', $voltarHistorico, $ajax);
    }

    if ($acao === 'tratar_pesquisa') {
        $pesquisaId = (int) ($_POST['pesquisa_id'] ?? 0);
        $tratamento = (string) ($_POST['tratamento'] ?? '');
        $ok = crmPesquisaTratar($pdo, $pesquisaId, $tratamento, $autor);
        crmEnviosResponder($ok, $ok ? 'Alerta de satisfação marcado como tratado.' : 'Pesquisa não encontrada.',
            'crm-envios.php?' . http_build_query(['aba' => 'pesquisa', 'casa' => (string) $filtros['casa'], 'filtro_pesquisa' => $filtros['filtro_pesquisa']]), $ajax);
    }

    if ($acao === 'usar_modelo') {
        // Atalho: escolhe o modelo da tela como o padrão da finalidade.
        $mapaFin = ['lembretes' => 'lembrete', 'aniversariantes' => 'aniversario', 'pesquisa' => 'pesquisa', 'retorno' => 'retorno'];
        $finalidade = $mapaFin[$aba] ?? 'lembrete';
        $template = crmBuscarTemplate($pdo, $filtros['modelo']);
        if ($template !== null) {
            crmSalvarAjustes($pdo, ['modelo_' . $finalidade => (string) $template['id']]);
        }
        crmEnviosResponder($template !== null, $template !== null ? 'Modelo "' . $template['nome'] . '" escolhido como padrão.' : 'Modelo não encontrado.',
            'crm-envios.php?' . http_build_query(['aba' => $aba]), $ajax);
    }

    crmEnviosResponder(false, 'Ação desconhecida.', 'crm-envios.php', $ajax);
}

// ── Dados da tela ───────────────────────────────────────────────────────────────
$aviso = $_SESSION['crm_aviso'] ?? null;
unset($_SESSION['crm_aviso']);

$templatesAprovados = $pdo->query("SELECT * FROM crm_templates WHERE status = 'APPROVED' AND suportado = 1 ORDER BY nome, idioma")->fetchAll(PDO::FETCH_ASSOC);
$finalidadeAba = ['lembretes' => 'lembrete', 'aniversariantes' => 'aniversario', 'pesquisa' => 'pesquisa', 'retorno' => 'retorno'][$aba] ?? null;
$templatePadrao = $finalidadeAba !== null ? crmTemplateFinalidade($pdo, $finalidadeAba) : null;
$template = $filtros['modelo'] > 0 ? crmBuscarTemplate($pdo, $filtros['modelo']) : $templatePadrao;
if ($template !== null && ($template['status'] !== 'APPROVED' || empty($template['suportado']))) {
    $template = null;
}
$mapaTemplate = $template !== null ? crmMapaVariaveis($template) : [];
$mapaIncompleto = false;
foreach ($mapaTemplate as $item) {
    $mapaIncompleto = $mapaIncompleto || $item['fonte'] === '';
}
$preco = $template !== null ? crmPrecoTemplate($template) : 0.0;
$modoTeste = !crmWhatsappConfigurado();
$avisosTecnicos = crmVerAvisosTecnicos();

$destinos = in_array($aba, ['lembretes', 'aniversariantes', 'pesquisa', 'retorno'], true) || ($aba === 'campanha' && isset($_GET['ver']))
    ? crmDestinosDaAba($pdo, $aba, $filtros) : [];
$resumoPesquisa = crmPesquisaResumo($pdo, $filtros['casa']);
$listaPesquisas = $aba === 'pesquisa' ? crmPesquisaListar($pdo, ['casa' => $filtros['casa'], 'filtro' => $filtros['filtro_pesquisa']]) : [];

/** Prévia da mensagem para o primeiro que vai receber (marcado de saída; se não houver, o primeiro sem bloqueio). */
function crmPreviaDestino(?array $template, array $destinos, array $fixos): string
{
    if ($template === null) {
        return '';
    }
    $candidatos = array_merge(
        array_filter($destinos, fn ($destino) => $destino['bloqueio'] === null && $destino['aviso'] === null),
        array_filter($destinos, fn ($destino) => $destino['bloqueio'] === null)
    );
    foreach ($candidatos as $destino) {
        return crmRenderizarTemplate((string) $template['corpo'], crmVariaveisPara(crmMapaVariaveis($template), $destino['contexto'], $fixos));
    }

    return (string) $template['corpo'];
}

/** O envio é cobrado para este destinatário? Utilidade dentro das 24 h não é. */
function crmDestinoCobravel(?array $template, array $destino): bool
{
    return $template === null || !($template['categoria'] === 'UTILITY' && $destino['janela_aberta']);
}

function crmSituacaoDestino(array $destino): string
{
    if ($destino['bloqueio'] !== null) {
        return '<span class="crm-selo crm-selo--cinza"><i class="fa-solid fa-ban" aria-hidden="true"></i> ' . e($destino['bloqueio']) . '</span>';
    }
    $html = '';
    if ($destino['envio'] !== null && in_array($destino['envio']['status'], ['falhou', 'ignorado'], true)) {
        $html .= '<span class="crm-selo crm-selo--vermelho" title="' . e((string) $destino['envio']['erro']) . '"><i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i> Falhou antes: '
            . e(mb_strimwidth((string) $destino['envio']['erro'], 0, 60, '…')) . '</span> ';
    }
    if ($destino['aviso'] !== null) {
        $html .= '<span class="crm-selo crm-selo--ambar"><i class="fa-solid fa-circle-info" aria-hidden="true"></i> ' . e($destino['aviso']) . '</span>';
    }
    if ($html === '') {
        $html = $destino['janela_aberta']
            ? '<span class="crm-selo crm-selo--verde" title="O cliente escreveu nas últimas 24 h"><i class="fa-solid fa-comment-dots" aria-hidden="true"></i> Conversa aberta</span>'
            : '<span class="crm-selo crm-selo--azul"><i class="fa-solid fa-paper-plane" aria-hidden="true"></i> Pronto</span>';
    }

    return $html;
}

function crmLinkConversa(array $destino): string
{
    if ($destino['conversa'] !== null) {
        return '<a class="crm-link-conversa" href="crm.php?c=' . (int) $destino['conversa']['id'] . '" title="Abrir a conversa"><i class="fa-solid fa-comments" aria-hidden="true"></i><span class="sr-only">Abrir a conversa</span></a>';
    }

    return '';
}

$lotes = [];
$loteAtual = null;
$enviosLote = [];
if ($aba === 'historico') {
    $lotes = $pdo->query(
        "SELECT l.*, SUM(e.status = 'enviado') AS enviados, SUM(e.status = 'falhou') AS falhas,
            SUM(e.status = 'pendente' OR e.status = 'enviando') AS pendentes, SUM(e.status = 'ignorado') AS ignorados
         FROM crm_lotes l LEFT JOIN crm_envios e ON e.lote_id = l.id
         GROUP BY l.id ORDER BY l.id DESC LIMIT 60"
    )->fetchAll(PDO::FETCH_ASSOC);
    $loteId = (int) ($_GET['lote'] ?? 0);
    if ($loteId > 0) {
        foreach ($lotes as $lote) {
            if ((int) $lote['id'] === $loteId) {
                $loteAtual = $lote;
            }
        }
        $stmt = $pdo->prepare(
            'SELECT e.*, m.status AS mensagem_status FROM crm_envios e LEFT JOIN crm_mensagens m ON m.id = e.mensagem_id
             WHERE e.lote_id = ? ORDER BY e.id'
        );
        $stmt->execute([$loteId]);
        $enviosLote = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}

$filaTotal = (int) $pdo->query("SELECT COUNT(*) FROM crm_envios WHERE status = 'pendente'")->fetchColumn();
$casasOpcoes = ['' => 'As duas casas'] + array_combine(CHURRASCARIAS_RESERVA, CHURRASCARIAS_RESERVA);

/** Select de modelos para os filtros da aba. */
function crmSelectModelos(array $templates, ?array $atual, string $nome = 'modelo'): string
{
    $html = '<select name="' . e($nome) . '" onchange="this.form.submit()" aria-label="Modelo">';
    $html .= '<option value="">Escolha o modelo</option>';
    foreach ($templates as $template) {
        $html .= '<option value="' . (int) $template['id'] . '"' . ($atual !== null && (int) $atual['id'] === (int) $template['id'] ? ' selected' : '') . '>'
            . e($template['nome'] . ' · ' . (CRM_CATEGORIAS_TEMPLATE[$template['categoria']] ?? $template['categoria']) . (!empty($template['exemplo']) ? ' · exemplo' : '')) . '</option>';
    }

    return $html . '</select>';
}

function crmDinheiroEnvio(float $valor): string
{
    return 'R$ ' . number_format($valor, 2, ',', '.');
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>CRM: envios - Churrascaria Pampulha</title>
    <link rel="stylesheet" href="style.css?v=<?= e(CRM_APP_VERSAO) ?>">
    <?php include __DIR__ . '/pwa-head.php'; ?>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
</head>
<body class="pagina-crm-envios">
    <?php include __DIR__ . '/menu-crm.php'; ?>

    <section class="painel-reservas<?= temaCasaraoAtivo() ? ' painel-reservas--casarao' : '' ?>">
        <div class="container crm-config crm-envios">
            <div class="crm-topo">
                <?= crmTelaNavegacao('crm-envios.php') ?>
            </div>

            <div class="panel-header">
                <div class="panel-header-icon"><i class="fa-solid fa-paper-plane"></i></div>
                <div>
                    <h2>Envios pelo WhatsApp<?php if ($avisosTecnicos): ?> <span class="badge badge-info">Desenvolvedor</span><?php endif; ?></h2>
                    <p>Lembrete das reservas, parabéns aos aniversariantes e campanhas, usando os clientes e as reservas do sistema. Sempre com modelo aprovado pela Meta.</p>
                </div>
            </div>

            <?php if ($modoTeste && $avisosTecnicos): ?>
                <p class="crm-faixa crm-faixa--aviso"><i class="fa-solid fa-flask"></i> <span><strong>Modo de teste:</strong> o WhatsApp não está conectado. Os envios ficam como "simulada" na conversa, sem custo e sem sair para ninguém. Bom para testar o fluxo inteiro.</span></p>
            <?php endif; ?>
            <?php if ($aviso !== null): ?>
                <p class="crm-faixa crm-faixa--<?= $aviso['tipo'] === 'ok' ? 'ok' : 'erro' ?>" role="status"><i class="fa-solid <?= $aviso['tipo'] === 'ok' ? 'fa-circle-check' : 'fa-triangle-exclamation' ?>"></i> <span><?= e($aviso['texto']) ?></span></p>
            <?php endif; ?>
            <?php if ($filaTotal > 0 && $aba !== 'historico'): ?>
                <p class="crm-faixa crm-faixa--aviso"><i class="fa-solid fa-hourglass-half"></i> <span><?= $filaTotal ?> envio(s) ainda na fila. <a href="crm-envios.php?aba=historico">Ver no histórico</a> para continuar.</span></p>
            <?php endif; ?>

            <nav class="crm-envios-abas" aria-label="Tipo de envio">
                <?php foreach ($abas as $chave => [$icone, $rotulo]): ?>
                    <a href="crm-envios.php?aba=<?= e($chave) ?>" class="crm-envios-aba<?= $aba === $chave ? ' is-ativa' : '' ?>"<?= $aba === $chave ? ' aria-current="page"' : '' ?>><i class="fa-solid <?= e($icone) ?>" aria-hidden="true"></i> <?= e($rotulo) ?><?php if ($chave === 'pesquisa' && $resumoPesquisa['alertas_abertos'] > 0): ?> <span class="crm-contador" title="Alertas de nota baixa sem tratamento"><?= (int) $resumoPesquisa['alertas_abertos'] ?></span><?php endif; ?></a>
                <?php endforeach; ?>
            </nav>

            <?php if ($aba === 'pesquisa'): ?>
                <div class="reserva-form-card crm-pesquisa-painel">
                    <div class="card-header-bar"><i class="fa-solid fa-star"></i><h3>Resultados da pesquisa de satisfação<?= $filtros['casa'] !== null ? ' · ' . e($filtros['casa']) : '' ?></h3></div>
                    <div class="crm-cartoes-dia crm-funil-resumo">
                        <div class="crm-cartao-dia">
                            <i class="fa-solid fa-paper-plane" aria-hidden="true"></i>
                            <strong><?= $resumoPesquisa['enviadas'] ?></strong>
                            <span>pesquisa(s) enviada(s) · <?= $resumoPesquisa['respondidas'] ?> respondida(s)</span>
                        </div>
                        <div class="crm-cartao-dia">
                            <i class="fa-solid fa-star" aria-hidden="true"></i>
                            <strong><?= $resumoPesquisa['media'] !== null ? e(number_format($resumoPesquisa['media'], 1, ',', '.')) . '/5' : '---' ?></strong>
                            <span>nota média das respostas</span>
                        </div>
                        <div class="crm-cartao-dia">
                            <i class="fa-solid fa-thumbs-up" aria-hidden="true"></i>
                            <strong><?= $resumoPesquisa['altas'] ?></strong>
                            <span>nota(s) alta(s) (receberam o link do Google)</span>
                        </div>
                        <div class="crm-cartao-dia<?= $resumoPesquisa['alertas_abertos'] > 0 ? ' crm-cartao-dia--acao' : '' ?>">
                            <i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>
                            <strong><?= $resumoPesquisa['alertas_abertos'] ?></strong>
                            <span>alerta(s) para o gerente (<?= $resumoPesquisa['baixas'] ?> nota(s) baixa(s) no total)</span>
                        </div>
                    </div>

                    <div class="crm-botoes crm-pesquisa-filtros">
                        <?php foreach (['todas' => 'Todas', 'alertas' => 'Alertas abertos', 'baixas' => 'Notas baixas', 'respondidas' => 'Respondidas'] as $chaveFp => $rotuloFp): ?>
                            <a class="crm-botao-mini<?= $filtros['filtro_pesquisa'] === $chaveFp ? ' crm-botao-mini--ativo' : '' ?>" href="crm-envios.php?<?= e(http_build_query(['aba' => 'pesquisa', 'casa' => (string) $filtros['casa'], 'data_pesquisa' => $filtros['data_pesquisa'], 'filtro_pesquisa' => $chaveFp])) ?>"><?= e($rotuloFp) ?></a>
                        <?php endforeach; ?>
                        <a class="crm-link-botao crm-link-botao--acao" href="crm-configuracoes.php#automacoes"><i class="fa-solid fa-sliders"></i> Configurar link do Google e envio automático</a>
                    </div>

                    <?php if ($listaPesquisas === []): ?>
                        <p class="crm-vazio">Nenhuma pesquisa neste filtro ainda.</p>
                    <?php else: ?>
                        <div class="crm-tabela-rolagem">
                            <table class="crm-tabela">
                                <thead><tr><th>Visita</th><th>Cliente</th><th>Casa</th><th>Avaliação</th><th>Comentário / Tratamento</th><th></th></tr></thead>
                                <tbody>
                                    <?php foreach ($listaPesquisas as $pesq): ?>
                                        <tr class="<?= !empty($pesq['alerta']) && empty($pesq['tratada_em']) ? 'crm-linha--alerta' : '' ?>">
                                            <td><?= $pesq['data_visita'] ? e(crmDataCurta((string) $pesq['data_visita'])) : '---' ?></td>
                                            <td><strong><?= e($pesq['nome']) ?></strong><br><span class="crm-ajuda"><?= e($pesq['telefone']) ?></span></td>
                                            <td><?= e((string) ($pesq['churrascaria'] ?? '---')) ?></td>
                                            <td>
                                                <?php if ($pesq['respondida_em'] === null): ?>
                                                    <span class="crm-selo crm-selo--cinza">Aguardando resposta</span>
                                                <?php elseif (!empty($pesq['alerta'])): ?>
                                                    <span class="crm-selo crm-selo--vermelho"><i class="fa-solid fa-triangle-exclamation"></i> <?= e((string) $pesq['resposta']) ?> (<?= (int) $pesq['nota'] ?>/5)</span>
                                                <?php else: ?>
                                                    <span class="crm-selo crm-selo--verde"><i class="fa-solid fa-star"></i> <?= e((string) $pesq['resposta']) ?> (<?= (int) $pesq['nota'] ?>/5)</span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <?php if (!empty($pesq['comentario'])): ?>
                                                    <p class="crm-pesquisa-comentario">“<?= e($pesq['comentario']) ?>”</p>
                                                <?php endif; ?>
                                                <?php if (!empty($pesq['tratada_em'])): ?>
                                                    <span class="crm-selo crm-selo--verde"><i class="fa-solid fa-check"></i> Tratado por <?= e((string) $pesq['tratada_por']) ?> em <?= e(crmFormatarDataHora($pesq['tratada_em'])) ?></span>
                                                    <?= !empty($pesq['tratamento']) ? '<br><span class="crm-ajuda">' . e($pesq['tratamento']) . '</span>' : '' ?>
                                                <?php elseif (!empty($pesq['alerta'])): ?>
                                                    <form method="POST" action="crm-envios.php" class="crm-form--linha crm-pesquisa-tratar">
                                                        <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                                                        <input type="hidden" name="acao" value="tratar_pesquisa">
                                                        <input type="hidden" name="aba" value="pesquisa">
                                                        <input type="hidden" name="pesquisa_id" value="<?= (int) $pesq['id'] ?>">
                                                        <input type="hidden" name="casa" value="<?= e((string) $filtros['casa']) ?>">
                                                        <input type="hidden" name="filtro_pesquisa" value="<?= e($filtros['filtro_pesquisa']) ?>">
                                                        <input type="text" name="tratamento" maxlength="500" placeholder="O que foi feito? (opcional)">
                                                        <button type="submit" class="crm-botao-mini crm-botao-mini--verde"><i class="fa-solid fa-check"></i> Marcar tratado</button>
                                                    </form>
                                                <?php elseif ($pesq['respondida_em'] !== null): ?>
                                                    <span class="crm-ajuda">Respondida em <?= e(crmFormatarDataHora($pesq['respondida_em'])) ?></span>
                                                <?php else: ?>
                                                    <span class="crm-ajuda">Enviada em <?= e(crmFormatarDataHora($pesq['enviada_em'])) ?></span>
                                                <?php endif; ?>
                                            </td>
                                            <td><?= !empty($pesq['conversa_id']) ? '<a class="crm-link-conversa" href="crm.php?c=' . (int) $pesq['conversa_id'] . '" title="Abrir a conversa"><i class="fa-solid fa-comments"></i><span class="sr-only">Abrir a conversa</span></a>' : '' ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <?php if ($aba !== 'historico'): ?>
                <div class="reserva-form-card">
                    <form method="GET" action="crm-envios.php" class="crm-form--linha crm-envios-filtros">
                        <input type="hidden" name="aba" value="<?= e($aba) ?>">
                        <?php if ($aba === 'lembretes'): ?>
                            <label class="crm-campo"><span>Reservas do dia</span>
                                <span class="crm-data-setas">
                                    <a href="crm-envios.php?<?= e(http_build_query(['aba' => 'lembretes', 'data' => (new DateTime($filtros['data']))->modify('-1 day')->format('Y-m-d'), 'casa' => (string) $filtros['casa'], 'modelo' => $filtros['modelo'] ?: null])) ?>" aria-label="Dia anterior"><i class="fa-solid fa-chevron-left"></i></a>
                                    <input type="date" name="data" value="<?= e($filtros['data']) ?>" onchange="this.form.submit()">
                                    <a href="crm-envios.php?<?= e(http_build_query(['aba' => 'lembretes', 'data' => (new DateTime($filtros['data']))->modify('+1 day')->format('Y-m-d'), 'casa' => (string) $filtros['casa'], 'modelo' => $filtros['modelo'] ?: null])) ?>" aria-label="Próximo dia"><i class="fa-solid fa-chevron-right"></i></a>
                                </span></label>
                            <label class="crm-check crm-check--filtro"><input type="checkbox" name="pendentes" value="1"<?= $filtros['pendentes'] ? ' checked' : '' ?> onchange="if (!this.checked) { var h = document.createElement('input'); h.type = 'hidden'; h.name = 'pendentes'; h.value = '0'; this.form.appendChild(h); } this.form.submit()"> <span>Desmarcar as já confirmadas</span></label>
                        <?php elseif ($aba === 'aniversariantes'): ?>
                            <label class="crm-campo"><span>Período</span>
                                <select name="periodo" onchange="this.form.submit()">
                                    <option value="hoje"<?= $filtros['periodo'] === 'hoje' ? ' selected' : '' ?>>Hoje</option>
                                    <option value="semana"<?= $filtros['periodo'] === 'semana' ? ' selected' : '' ?>>Hoje e próximos 6 dias</option>
                                    <option value="mes"<?= $filtros['periodo'] === 'mes' ? ' selected' : '' ?>>Mês inteiro</option>
                                </select></label>
                            <?php if ($filtros['periodo'] === 'mes'): ?>
                                <label class="crm-campo"><span>Mês</span>
                                    <select name="mes" onchange="this.form.submit()">
                                        <?php for ($m = 1; $m <= 12; $m++): ?>
                                            <option value="<?= $m ?>"<?= $filtros['mes'] === $m ? ' selected' : '' ?>><?= e(mb_convert_case(CRM_MESES[$m], MB_CASE_TITLE, 'UTF-8')) ?></option>
                                        <?php endfor; ?>
                                    </select></label>
                            <?php endif; ?>
                        <?php elseif ($aba === 'pesquisa'): ?>
                            <label class="crm-campo"><span>Visitas do dia</span>
                                <span class="crm-data-setas">
                                    <a href="crm-envios.php?<?= e(http_build_query(['aba' => 'pesquisa', 'data_pesquisa' => (new DateTime($filtros['data_pesquisa']))->modify('-1 day')->format('Y-m-d'), 'casa' => (string) $filtros['casa'], 'modelo' => $filtros['modelo'] ?: null])) ?>" aria-label="Dia anterior"><i class="fa-solid fa-chevron-left"></i></a>
                                    <input type="date" name="data_pesquisa" value="<?= e($filtros['data_pesquisa']) ?>" onchange="this.form.submit()">
                                    <a href="crm-envios.php?<?= e(http_build_query(['aba' => 'pesquisa', 'data_pesquisa' => (new DateTime($filtros['data_pesquisa']))->modify('+1 day')->format('Y-m-d'), 'casa' => (string) $filtros['casa'], 'modelo' => $filtros['modelo'] ?: null])) ?>" aria-label="Próximo dia"><i class="fa-solid fa-chevron-right"></i></a>
                                </span></label>
                        <?php elseif ($aba === 'retorno'): ?>
                            <label class="crm-campo crm-campo--curto"><span>Sem reserva há mais de (dias)</span>
                                <input type="number" name="dias" min="7" max="3650" value="<?= (int) $filtros['dias'] ?>" onchange="this.form.submit()"></label>
                            <label class="crm-check crm-check--filtro">
                                <input type="checkbox" name="nunca" value="1"<?= $filtros['nunca'] ? ' checked' : '' ?> onchange="this.form.submit()">
                                <span>Incluir quem nunca reservou</span>
                            </label>
                        <?php else: ?>
                            <input type="hidden" name="ver" value="1">
                            <label class="crm-campo"><span>Público</span>
                                <select name="publico" id="crm-publico">
                                    <?php foreach (CRM_PUBLICOS_CAMPANHA as $valorPublico => $rotuloPublico): ?>
                                        <option value="<?= e($valorPublico) ?>"<?= $filtros['publico'] === $valorPublico ? ' selected' : '' ?>><?= e($rotuloPublico) ?></option>
                                    <?php endforeach; ?>
                                </select></label>
                            <label class="crm-campo" data-publico="aniversariantes_mes"<?= $filtros['publico'] !== 'aniversariantes_mes' ? ' hidden' : '' ?>><span>Mês</span>
                                <select name="mes">
                                    <?php for ($m = 1; $m <= 12; $m++): ?>
                                        <option value="<?= $m ?>"<?= $filtros['mes'] === $m ? ' selected' : '' ?>><?= e(mb_convert_case(CRM_MESES[$m], MB_CASE_TITLE, 'UTF-8')) ?></option>
                                    <?php endfor; ?>
                                </select></label>
                            <label class="crm-campo" data-publico="inativos"<?= $filtros['publico'] !== 'inativos' ? ' hidden' : '' ?>><span>Sem reserva há mais de (dias)</span>
                                <input type="number" name="dias" min="7" max="3650" value="<?= (int) $filtros['dias'] ?>"></label>
                            <label class="crm-check crm-check--filtro" data-publico="inativos"<?= $filtros['publico'] !== 'inativos' ? ' hidden' : '' ?>><input type="checkbox" name="nunca" value="1"<?= $filtros['nunca'] ? ' checked' : '' ?>> <span>Incluir quem nunca reservou</span></label>
                            <label class="crm-campo" data-publico="vieram"<?= $filtros['publico'] !== 'vieram' ? ' hidden' : '' ?>><span>De</span><input type="date" name="de" value="<?= e($filtros['de']) ?>"></label>
                            <label class="crm-campo" data-publico="vieram"<?= $filtros['publico'] !== 'vieram' ? ' hidden' : '' ?>><span>Até</span><input type="date" name="ate" value="<?= e($filtros['ate']) ?>"></label>
                            <label class="crm-campo" data-publico="reserva_dia"<?= $filtros['publico'] !== 'reserva_dia' ? ' hidden' : '' ?>><span>Dia da reserva</span><input type="date" name="data_reserva" value="<?= e($filtros['data_reserva']) ?>"></label>
                        <?php endif; ?>
                        <label class="crm-campo"><span>Casa</span>
                            <select name="casa"<?= $aba !== 'campanha' ? ' onchange="this.form.submit()"' : '' ?>>
                                <?php foreach ($casasOpcoes as $valorCasa => $rotuloCasa): ?>
                                    <option value="<?= e($valorCasa) ?>"<?= (string) $filtros['casa'] === (string) $valorCasa ? ' selected' : '' ?>><?= e($rotuloCasa) ?></option>
                                <?php endforeach; ?>
                            </select></label>
                        <label class="crm-campo"><span>Modelo</span><?= crmSelectModelos($templatesAprovados, $template) ?></label>
                        <?php if ($aba === 'campanha' && $template !== null): ?>
                            <?php foreach ($mapaTemplate as $indice => $item): ?>
                                <?php if ($item['fonte'] === 'fixo'): ?>
                                    <label class="crm-campo"><span>Texto da variável {{<?= $indice + 1 ?>}}</span>
                                        <input type="text" name="fixos[<?= $indice ?>]" maxlength="300" value="<?= e($filtros['fixos'][$indice] ?? $item['texto']) ?>"></label>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        <?php endif; ?>
                        <?php if ($aba === 'campanha'): ?>
                            <button type="submit" class="btn btn-outline btn-sm"><i class="fa-solid fa-users-viewfinder"></i>Ver público e prévia</button>
                        <?php else: ?>
                            <noscript><button type="submit" class="btn btn-outline btn-sm">Atualizar</button></noscript>
                        <?php endif; ?>
                    </form>

                    <?php if ($templatesAprovados === []): ?>
                        <p class="crm-faixa crm-faixa--aviso"><i class="fa-solid fa-file-circle-exclamation"></i> <span>Nenhum modelo aprovado. Crie os modelos na Meta e sincronize em <a href="crm-configuracoes.php#modelos">Ajustes do CRM</a>, ou use "Criar modelos de exemplo" no modo de teste.</span></p>
                    <?php elseif ($template === null): ?>
                        <p class="crm-faixa crm-faixa--aviso"><i class="fa-solid fa-file-circle-question"></i> <span>Escolha o modelo acima<?= $finalidadeAba !== null ? ' (ou defina o padrão em <a href="crm-configuracoes.php#automacoes">Ajustes do CRM &gt; Automações</a>)' : '' ?>.</span></p>
                    <?php else: ?>
                        <div class="crm-envio-modelo">
                            <div>
                                <strong><i class="fa-solid fa-file-lines"></i> <?= e($template['nome']) ?></strong>
                                <span class="crm-selo <?= $template['categoria'] === 'MARKETING' ? 'crm-selo--ambar' : 'crm-selo--verde' ?>"><?= e(CRM_CATEGORIAS_TEMPLATE[$template['categoria']] ?? $template['categoria']) ?> · ~<?= e(crmDinheiroEnvio($preco)) ?> cada</span>
                                <?php if (!empty($template['exemplo'])): ?><span class="crm-selo crm-selo--cinza">exemplo do modo de teste</span><?php endif; ?>
                                <?php if ($finalidadeAba !== null && ($templatePadrao === null || (int) $templatePadrao['id'] !== (int) $template['id'])): ?>
                                    <form method="POST" action="crm-envios.php" class="crm-form-inline">
                                        <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                                        <input type="hidden" name="acao" value="usar_modelo">
                                        <input type="hidden" name="aba" value="<?= e($aba) ?>">
                                        <input type="hidden" name="modelo" value="<?= (int) $template['id'] ?>">
                                        <button type="submit" class="crm-link-botao crm-link-botao--acao">Usar como padrão <?= ['lembretes' => 'dos lembretes', 'aniversariantes' => 'dos parabéns', 'pesquisa' => 'da pesquisa', 'retorno' => 'de quem sumiu'][$aba] ?? '' ?></button>
                                    </form>
                                <?php endif; ?>
                            </div>
                            <div class="crm-template-previa"><?= nl2br(e(crmPreviaDestino($template, $destinos, $filtros['fixos']))) ?></div>
                            <?php $botoesModelo = crmBotoesTemplate($template); ?>
                            <?php if ($botoesModelo !== []): ?>
                                <div class="crm-msg-botoes"><?php foreach ($botoesModelo as $botao): ?><span class="crm-msg-botao"><i class="fa-solid fa-reply" aria-hidden="true"></i> <?= e($botao['texto']) ?></span><?php endforeach; ?></div>
                            <?php endif; ?>
                            <?php if ($mapaIncompleto): ?>
                                <p class="crm-faixa crm-faixa--erro"><i class="fa-solid fa-triangle-exclamation"></i> <span>Falta dizer de onde vem alguma variável deste modelo. Ajuste em <a href="crm-configuracoes.php#modelos">Ajustes do CRM &gt; Modelos</a>.</span></p>
                            <?php endif; ?>
                            <?php if ($aba === 'lembretes' && crmBotoesTemplate($template) === []): ?>
                                <p class="crm-ajuda"><i class="fa-solid fa-lightbulb"></i> Dica: com botões de resposta rápida ("Confirmar presença" / "Preciso cancelar") no modelo, o cliente confirma com um toque e a reserva fica "Confirmado" sozinha.</p>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                </div>

                <?php if ($aba === 'campanha' && !isset($_GET['ver'])): ?>
                    <div class="reserva-form-card">
                        <p class="crm-ajuda"><i class="fa-solid fa-circle-info"></i> Escolha o público e o modelo e clique em <strong>Ver público e prévia</strong>. Nada é enviado antes da confirmação.</p>
                        <ul class="crm-ajuda crm-lista-dicas">
                            <li><strong>Marketing</strong> (promoção, convite, evento) custa cerca de <?= e(crmDinheiroEnvio((crmConfig()['preco_usd']['MARKETING'] ?? 0) * crmConfig()['dolar'])) ?> por mensagem e é sempre cobrado. <strong>Utilidade</strong> (aviso sobre reserva) custa bem menos.</li>
                            <li>Quem pediu para sair ("SAIR", "PARAR") nunca recebe. Telefones repetidos recebem uma vez só.</li>
                            <li>Números novos na Meta começam com limite de envios iniciados pela empresa por dia (ex.: 250 pessoas). Se a Meta pedir para esperar, o envio para e continua na próxima rodada.</li>
                        </ul>
                    </div>
                <?php else: ?>
                    <?php
                    $validos = array_filter($destinos, fn ($destino) => $destino['bloqueio'] === null);
                    $marcadosInicio = array_filter($validos, fn ($destino) => $destino['aviso'] === null);
                    ?>
                    <form method="POST" action="crm-envios.php" class="crm-envios-lista" id="crm-form-lote" data-preco="<?= e(number_format($preco, 4, '.', '')) ?>">
                        <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                        <input type="hidden" name="acao" value="criar_lote">
                        <input type="hidden" name="aba" value="<?= e($aba) ?>">
                        <input type="hidden" name="modelo" value="<?= (int) ($template['id'] ?? 0) ?>">
                        <?php foreach (['data', 'data_pesquisa', 'periodo', 'mes', 'publico', 'dias', 'de', 'ate', 'data_reserva'] as $campoFiltro): ?>
                            <input type="hidden" name="<?= e($campoFiltro) ?>" value="<?= e((string) $filtros[$campoFiltro]) ?>">
                        <?php endforeach; ?>
                        <input type="hidden" name="casa" value="<?= e((string) $filtros['casa']) ?>">
                        <input type="hidden" name="pendentes" value="<?= $filtros['pendentes'] ? '1' : '0' ?>">
                        <input type="hidden" name="nunca" value="<?= $filtros['nunca'] ? '1' : '0' ?>">
                        <?php foreach ($filtros['fixos'] as $indice => $valorFixo): ?>
                            <input type="hidden" name="fixos[<?= (int) $indice ?>]" value="<?= e($valorFixo) ?>">
                        <?php endforeach; ?>

                        <div class="reserva-form-card">
                            <div class="crm-envios-resumo">
                                <h3>
                                    <?php if ($aba === 'lembretes'): ?>
                                        <i class="fa-solid fa-utensils"></i> <?= count($destinos) ?> reserva(s) em <?= e(crmDataExtenso($filtros['data'], true)) ?><?= $filtros['casa'] !== null ? ' · ' . e($filtros['casa']) : '' ?>
                                    <?php elseif ($aba === 'aniversariantes'): ?>
                                        <i class="fa-solid fa-cake-candles"></i> <?= count($destinos) ?> aniversariante(s)
                                    <?php elseif ($aba === 'pesquisa'): ?>
                                        <i class="fa-solid fa-star"></i> <?= count($destinos) ?> visita(s) de <?= e(crmDataExtenso($filtros['data_pesquisa'], true)) ?> para enviar pesquisa<?= $filtros['casa'] !== null ? ' · ' . e($filtros['casa']) : '' ?>
                                    <?php elseif ($aba === 'retorno'): ?>
                                        <i class="fa-solid fa-user-clock"></i> <?= count($destinos) ?> cliente(s) sem reserva há mais de <?= (int) $filtros['dias'] ?> dias<?= $filtros['casa'] !== null ? ' · ' . e($filtros['casa']) : '' ?>
                                    <?php else: ?>
                                        <i class="fa-solid fa-users"></i> <?= count($validos) ?> pessoa(s) podem receber<?= count($destinos) > count($validos) ? ' · ' . (count($destinos) - count($validos)) . ' fora' : '' ?>
                                    <?php endif; ?>
                                </h3>
                                <?php if ($aba !== 'campanha' && $validos !== []): ?>
                                    <div class="crm-botoes">
                                        <button type="button" class="crm-link-botao crm-link-botao--acao" data-marcar="todos">Marcar todos</button>
                                        <button type="button" class="crm-link-botao crm-link-botao--acao" data-marcar="nenhum">Desmarcar</button>
                                    </div>
                                <?php endif; ?>
                            </div>

                            <?php if ($destinos === []): ?>
                                <p class="crm-vazio"><?= ['lembretes' => 'Nenhuma reserva ativa neste dia.', 'aniversariantes' => 'Nenhum aniversariante no período (só entram clientes com data de nascimento).', 'pesquisa' => 'Nenhuma reserva elegível neste dia (canceladas e faltas não entram).', 'retorno' => 'Nenhum cliente sumido há mais de ' . (int) $filtros['dias'] . ' dias neste filtro.'][$aba] ?? 'Ninguém neste público.' ?></p>
                            <?php else: ?>
                                <div class="crm-tabela-rolagem">
                                    <table class="crm-tabela crm-tabela-envios">
                                        <thead>
                                            <tr>
                                                <?php if ($aba !== 'campanha'): ?><th class="crm-coluna-check"><span class="sr-only">Enviar</span></th><?php endif; ?>
                                                <?php if ($aba === 'lembretes' || $aba === 'pesquisa'): ?>
                                                    <th>Hora</th><th>Cliente</th><th>Pessoas</th><th>Casa</th><th>Telefone</th><th><?= $aba === 'pesquisa' ? 'Presença' : 'Confirmação' ?></th>
                                                <?php elseif ($aba === 'aniversariantes'): ?>
                                                    <th>Dia</th><th>Cliente</th><th>Idade</th><th>Telefone</th><th>Casa</th><th>Última reserva</th>
                                                <?php elseif ($aba === 'retorno'): ?>
                                                    <th>Cliente</th><th>Telefone</th><th>Casa</th><th>Última visita</th><th>Sumido há</th><th>Reservas</th>
                                                <?php else: ?>
                                                    <th>Cliente</th><th>Telefone</th><th>Casa</th><th>Reserva</th>
                                                <?php endif; ?>
                                                <th>Situação</th><th><span class="sr-only">Conversa</span></th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach (array_slice($destinos, 0, $aba === 'campanha' ? 300 : 1000) as $destino): ?>
                                                <?php $podeEnviar = $destino['bloqueio'] === null; ?>
                                                <tr class="<?= $podeEnviar ? '' : 'crm-linha--bloqueada' ?>">
                                                    <?php if ($aba !== 'campanha'): ?>
                                                        <td class="crm-coluna-check">
                                                            <input type="checkbox" name="ids[]" value="<?= (int) $destino['id'] ?>" aria-label="Enviar para <?= e($destino['nome']) ?>"
                                                                   data-cobravel="<?= crmDestinoCobravel($template, $destino) ? '1' : '0' ?>"
                                                                   <?= $podeEnviar ? ($destino['aviso'] === null ? 'checked' : '') : 'disabled' ?>>
                                                        </td>
                                                    <?php endif; ?>
                                                    <?php if ($aba === 'lembretes' || $aba === 'pesquisa'): ?>
                                                        <td><strong><?= e(crmHoraFalada((string) $destino['reserva']['hora_reserva'])) ?></strong></td>
                                                        <td><?= e($destino['nome']) ?><?= $destino['reserva']['tipo_reserva'] ? '<br><span class="crm-ajuda">' . e($destino['reserva']['tipo_reserva']) . '</span>' : '' ?></td>
                                                        <td><?= (int) $destino['reserva']['pessoas'] ?></td>
                                                        <td><?= e($destino['reserva']['churrascaria']) ?></td>
                                                        <td><?= e($destino['telefone']) ?></td>
                                                        <?php if ($aba === 'pesquisa'): ?>
                                                            <td><?= $destino['reserva']['pessoas_compareceram'] !== null ? '<span class="crm-selo crm-selo--verde">' . (int) $destino['reserva']['pessoas_compareceram'] . ' vieram</span>' : '<span class="crm-ajuda">sem registro</span>' ?></td>
                                                        <?php else: ?>
                                                            <td><?= $destino['reserva']['confirmacao'] === 'Confirmado' ? '<span class="crm-selo crm-selo--verde">Confirmada</span>' : '<span class="crm-selo crm-selo--ambar">Pendente</span>' ?></td>
                                                        <?php endif; ?>
                                                    <?php elseif ($aba === 'aniversariantes'): ?>
                                                        <td><strong><?= e($destino['aniversario']['data'] ?? '---') ?></strong><?= isset($destino['aniversario']) && $destino['aniversario']['dias'] === 0 ? ' <span class="crm-selo crm-selo--aniversario crm-selo--destaque">hoje</span>' : '' ?></td>
                                                        <td><?= e($destino['nome']) ?></td>
                                                        <td><?= isset($destino['aniversario']['idade']) ? (int) $destino['aniversario']['idade'] . ' anos' : '---' ?></td>
                                                        <td><?= e($destino['telefone']) ?></td>
                                                        <td><?= e((string) ($destino['cliente']['churrascaria'] ?? '---')) ?></td>
                                                        <td><?php if (!empty($destino['ultima_reserva'])): ?><?= e(date('d/m/Y', strtotime($destino['ultima_reserva']))) ?><?php if ($destino['ultima_reserva'] > date('Y-m-d')): ?> <span class="crm-selo crm-selo--verde" title="Reserva marcada para depois de hoje">marcada</span><?php endif; ?><?php else: ?>nunca<?php endif; ?></td>
                                                    <?php elseif ($aba === 'retorno'): ?>
                                                        <td><strong><?= e($destino['nome']) ?></strong></td>
                                                        <td><?= e($destino['telefone']) ?></td>
                                                        <td><?= e((string) ($destino['cliente']['churrascaria'] ?? '---')) ?></td>
                                                        <td><?= !empty($destino['ultima_reserva']) ? e(date('d/m/Y', strtotime($destino['ultima_reserva']))) : '<span class="crm-ajuda">nunca</span>' ?></td>
                                                        <td><?= $destino['dias_sumido'] !== null ? (int) $destino['dias_sumido'] . ' dias' : '---' ?></td>
                                                        <td><?= (int) ($destino['total_reservas'] ?? 0) ?></td>
                                                    <?php else: ?>
                                                        <td><?= e($destino['nome']) ?></td>
                                                        <td><?= e($destino['telefone']) ?></td>
                                                        <td><?= e((string) ($destino['cliente']['churrascaria'] ?? '---')) ?></td>
                                                        <td><?= !empty($destino['reserva']) ? e(crmQuandoReserva($destino['reserva'])) : '---' ?></td>
                                                    <?php endif; ?>
                                                    <td><?= crmSituacaoDestino($destino) ?></td>
                                                    <td><?= crmLinkConversa($destino) ?></td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                                <?php if ($aba === 'campanha' && count($destinos) > 300): ?>
                                    <p class="crm-ajuda">Mostrando 300 de <?= count($destinos) ?>. Todos os que podem receber entram no envio.</p>
                                <?php endif; ?>
                            <?php endif; ?>
                        </div>

                        <?php if ($validos !== [] && $template !== null): ?>
                            <?php
                            $cobraveisCampanha = count(array_filter($validos, fn ($destino) => $destino['aviso'] === null && crmDestinoCobravel($template, $destino)));
                            $totalCampanha = count(array_filter($validos, fn ($destino) => $destino['aviso'] === null));
                            ?>
                            <div class="crm-envios-rodape" id="crm-envios-rodape">
                                <div class="crm-envios-conta">
                                    <strong id="crm-selecionados"><?= $aba === 'campanha' ? $totalCampanha : count($marcadosInicio) ?></strong> para enviar
                                    · custo estimado <strong id="crm-custo-estimado"><?= e(crmDinheiroEnvio(($aba === 'campanha' ? $cobraveisCampanha : count(array_filter($marcadosInicio, fn ($destino) => crmDestinoCobravel($template, $destino)))) * $preco)) ?></strong>
                                    <?php if ($modoTeste && $avisosTecnicos): ?><span class="crm-selo crm-selo--cinza">modo de teste: R$ 0,00 de verdade</span><?php endif; ?>
                                </div>
                                <?php if ($aba === 'campanha'): ?>
                                    <label class="crm-campo crm-campo--curto"><span>Nome da campanha (para o histórico)</span>
                                        <input type="text" name="nome_campanha" maxlength="120" placeholder="Ex.: Rodízio especial de dezembro"></label>
                                    <label class="crm-check crm-check--alerta"><input type="checkbox" name="confirmado" value="1" required>
                                        <span>Confirmo o envio para <?= $totalCampanha ?> pessoa(s), custo estimado de <?= e(crmDinheiroEnvio($cobraveisCampanha * $preco)) ?></span></label>
                                <?php endif; ?>
                                <button type="submit" class="btn btn-primary" id="crm-enviar-lote"<?= $mapaIncompleto ? ' disabled' : '' ?>>
                                    <i class="fa-solid fa-paper-plane"></i><?= ['lembretes' => 'Enviar lembretes', 'aniversariantes' => 'Enviar parabéns', 'pesquisa' => 'Enviar pesquisa', 'retorno' => 'Enviar campanha de retorno', 'campanha' => 'Enviar campanha'][$aba] ?? 'Enviar' ?>
                                </button>
                            </div>
                        <?php endif; ?>
                    </form>
                <?php endif; ?>

                <div class="crm-progresso" id="crm-progresso" hidden aria-live="polite">
                    <div class="crm-progresso-barra"><span id="crm-progresso-preenchido"></span></div>
                    <p id="crm-progresso-texto">Preparando...</p>
                </div>
            <?php else: ?>
                <div class="reserva-form-card">
                    <?php if ($lotes === []): ?>
                        <p class="crm-vazio">Nenhum envio ainda.</p>
                    <?php else: ?>
                        <div class="crm-tabela-rolagem">
                            <table class="crm-tabela">
                                <thead><tr><th>Quando</th><th>Tipo</th><th>Descrição</th><th>Modelo</th><th>Enviados</th><th>Falhas</th><th>Na fila</th><th>Quem</th><th></th></tr></thead>
                                <tbody>
                                    <?php foreach ($lotes as $lote): ?>
                                        <tr class="<?= $loteAtual !== null && (int) $loteAtual['id'] === (int) $lote['id'] ? 'is-atual' : '' ?>">
                                            <td><?= e(crmFormatarDataHora($lote['criado_em'])) ?></td>
                                            <td><?= e(CRM_TIPOS_ENVIO[$lote['tipo']] ?? $lote['tipo']) ?><?= $lote['automatico'] ? ' <span class="crm-selo crm-selo--cinza"><i class="fa-solid fa-robot"></i> automático</span>' : '' ?></td>
                                            <td><?= e($lote['descricao']) ?></td>
                                            <td><?= e((string) $lote['template_nome']) ?></td>
                                            <td><?= (int) $lote['enviados'] ?> / <?= (int) $lote['total'] ?></td>
                                            <td><?= (int) $lote['falhas'] > 0 ? '<span class="crm-selo crm-selo--vermelho">' . (int) $lote['falhas'] . '</span>' : '0' ?><?= (int) $lote['ignorados'] > 0 ? ' <span class="crm-ajuda">(+' . (int) $lote['ignorados'] . ' não enviados)</span>' : '' ?></td>
                                            <td><?= (int) $lote['pendentes'] ?></td>
                                            <td><?= e((string) $lote['criado_por_nome']) ?></td>
                                            <td class="crm-acoes-lote">
                                                <a href="crm-envios.php?aba=historico&amp;lote=<?= (int) $lote['id'] ?>" class="crm-link-botao crm-link-botao--acao">Ver</a>
                                                <?php if ((int) $lote['pendentes'] > 0): ?>
                                                    <button type="button" class="crm-link-botao crm-link-botao--acao" data-continuar-lote="<?= (int) $lote['id'] ?>">Continuar</button>
                                                    <form method="POST" action="crm-envios.php" class="crm-form-inline" onsubmit="return confirm('Tirar da fila o que ainda não saiu?')">
                                                        <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                                                        <input type="hidden" name="acao" value="cancelar_fila">
                                                        <input type="hidden" name="aba" value="historico">
                                                        <input type="hidden" name="lote_id" value="<?= (int) $lote['id'] ?>">
                                                        <button type="submit" class="crm-link-botao">Cancelar fila</button>
                                                    </form>
                                                <?php endif; ?>
                                                <?php if ((int) $lote['falhas'] > 0): ?>
                                                    <form method="POST" action="crm-envios.php" class="crm-form-inline" data-reenviar-lote="<?= (int) $lote['id'] ?>" onsubmit="return confirm('Tentar de novo os envios que falharam?')">
                                                        <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                                                        <input type="hidden" name="acao" value="reenviar_falhas">
                                                        <input type="hidden" name="aba" value="historico">
                                                        <input type="hidden" name="lote_id" value="<?= (int) $lote['id'] ?>">
                                                        <button type="submit" class="crm-link-botao crm-link-botao--acao">Reenviar falhas</button>
                                                    </form>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>

                <div class="crm-progresso" id="crm-progresso" hidden aria-live="polite">
                    <div class="crm-progresso-barra"><span id="crm-progresso-preenchido"></span></div>
                    <p id="crm-progresso-texto">Preparando...</p>
                </div>

                <?php if ($loteAtual !== null): ?>
                    <div class="reserva-form-card">
                        <div class="card-header-bar"><i class="fa-solid fa-list-check"></i><h3><?= e($loteAtual['descricao']) ?></h3></div>
                        <div class="crm-tabela-rolagem">
                            <table class="crm-tabela">
                                <thead><tr><th>Cliente</th><th>Telefone</th><th>Situação</th><th>No WhatsApp</th><th>Quando</th><th><span class="sr-only">Conversa</span></th></tr></thead>
                                <tbody>
                                    <?php foreach ($enviosLote as $envio): ?>
                                        <tr>
                                            <td><?= e($envio['nome']) ?></td>
                                            <td><?= e(crmTelefoneExibicao((string) $envio['telefone'])) ?></td>
                                            <td>
                                                <?php
                                                $classeStatus = ['enviado' => 'verde', 'falhou' => 'vermelho', 'ignorado' => 'cinza', 'pendente' => 'ambar', 'enviando' => 'ambar'][$envio['status']] ?? 'cinza';
                                                ?>
                                                <span class="crm-selo crm-selo--<?= $classeStatus ?>"><?= e(CRM_STATUS_ENVIO[$envio['status']] ?? $envio['status']) ?></span>
                                                <?= $envio['erro'] ? '<br><span class="crm-ajuda">' . e($envio['erro']) . '</span>' : '' ?>
                                            </td>
                                            <td><?= e((string) ($envio['mensagem_status'] ?? '---')) ?></td>
                                            <td><?= e(crmFormatarDataHora($envio['enviado_em'] ?? $envio['tentado_em'])) ?></td>
                                            <td><?= $envio['conversa_id'] ? '<a class="crm-link-conversa" href="crm.php?c=' . (int) $envio['conversa_id'] . '" title="Abrir a conversa"><i class="fa-solid fa-comments"></i><span class="sr-only">Abrir a conversa</span></a>' : '' ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </section>

    <div class="crm-toasts" id="crm-toasts" aria-live="polite"></div>
    <script>window.CrmEnviosConfig = <?= json_encode(['csrf' => csrfToken(), 'aba' => $aba], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
    <script src="crm-envios.js?v=20261201-1"></script>
    <?php renderizarControleSessao(); ?>
</body>
</html>
