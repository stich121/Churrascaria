<?php
// CRM: relatórios de atendimento e vendas (só o desenvolvedor nesta fase).
// Filtros: período (hoje, ontem, 7/30 dias, este mês, mês passado ou datas escolhidas), canal e atendente.
// Cálculos em lib/CrmRelatorios.php (crmRelatorio). Cada número tem a variação contra o período anterior
// do mesmo tamanho. ?exportar=atendentes|dias|vendas|atendimentos baixa a tabela em CSV (abre no Excel).
// A casa escolhida no topo vale para as vendas e as reservas; as conversas são das duas casas.

require __DIR__ . '/auth.php';
require __DIR__ . '/conexao.php';
require_once __DIR__ . '/lib/Crm.php';
require_once __DIR__ . '/lib/CrmTela.php';
exigirDesenvolvedor();

garantirTabelaClientes($pdo);
garantirColunaChurrascaria($pdo);
crmGarantirTabelas($pdo);

$periodo = crmRelPeriodo((string) ($_GET['periodo'] ?? '7dias'), $_GET['de'] ?? null, $_GET['ate'] ?? null);
$canal = array_key_exists($_GET['canal'] ?? '', CRM_CANAIS) ? (string) $_GET['canal'] : '';
$casa = nomeChurrascariaSelecionada();

// Relatório sem filtro de atendente: dá a tabela por pessoa e as opções do filtro.
$geral = crmRelatorio($pdo, $periodo, ['canal' => $canal, 'casa' => $casa]);
$atendente = (string) ($_GET['atendente'] ?? '');
if ($atendente !== '' && !isset($geral['pessoas'][$atendente])) {
    $atendente = '';
}
$relatorio = $atendente === '' ? $geral : crmRelatorio($pdo, $periodo, ['canal' => $canal, 'casa' => $casa, 'atendente' => $atendente]);
$anterior = crmRelatorio($pdo, crmRelPeriodoAnterior($periodo), ['canal' => $canal, 'casa' => $casa, 'atendente' => $atendente]);
$cartoes = $relatorio['cartoes'];
$antes = $anterior['cartoes'];
$filtrosUrl = array_filter([
    'periodo' => $periodo['chave'],
    'de' => $periodo['chave'] === 'personalizado' ? $periodo['de'] : null,
    'ate' => $periodo['chave'] === 'personalizado' ? $periodo['ate'] : null,
    'canal' => $canal,
    'atendente' => $atendente,
], fn ($v) => $v !== null && $v !== '');

// ── Exportar CSV (separado por ";" e com BOM, para o Excel em português) ─────────
$exportar = (string) ($_GET['exportar'] ?? '');
if (in_array($exportar, ['atendentes', 'dias', 'vendas', 'atendimentos'], true)) {
    $minutos = fn (?float $s) => $s === null ? '' : number_format($s / 60, 1, ',', '');
    $linhas = [];
    if ($exportar === 'atendentes') {
        $linhas[] = ['Atendente', 'Mensagens enviadas', 'Respostas', 'Conversas atendidas', 'Atendimentos (principal)', 'Primeiras respostas',
            '1ª resposta média (min, no horário)', 'Resposta média (min, no horário)', 'Resposta mediana (min)', 'Resposta média corrida (min)',
            '% em até 15 min', 'Tempo ativo (min)', 'Duração média do atendimento (min)', 'Assumidas', 'Encerradas', 'Vendas', 'Valor vendido',
            'Pessoas', 'Perdidas', 'Conversão', 'Ticket médio'];
        foreach ($geral['pessoas'] as $p) {
            $linhas[] = [$p['nome'], $p['mensagens'], $p['respostas'], $p['conversas'], $p['atendimentos'], $p['primeiras'],
                $minutos($p['primeira_media']), $minutos($p['media_util']), $minutos($p['mediana_util']), $minutos($p['media_real']),
                $p['pct_meta'] === null ? '' : number_format($p['pct_meta'] * 100, 1, ',', ''), $minutos((float) $p['tempo_ativo']),
                $minutos($p['duracao_media']), $p['assumidas'], $p['encerradas'], $p['vendas'], number_format($p['valor'], 2, ',', ''),
                $p['pessoas'], $p['perdidas'], $p['conversao'] === null ? '' : number_format($p['conversao'] * 100, 1, ',', ''),
                $p['ticket'] === null ? '' : number_format($p['ticket'], 2, ',', '')];
        }
    } elseif ($exportar === 'dias') {
        $linhas[] = ['Dia', 'Recebidas', 'Respostas', 'Automáticas', 'Envios em lote', 'Contatos que escreveram', 'Contatos atendidos',
            'Contatos novos', 'Atendimentos', 'Resposta média (min, no horário)', 'Vendas', 'Valor vendido', 'Pessoas'];
        foreach ($relatorio['dias'] as $dia => $d) {
            $linhas[] = [date('d/m/Y', strtotime($dia)), $d['recebidas'], $d['respostas'], $d['automaticas'], $d['lote'], $d['contatos'],
                $d['atendidos'], $d['novos'], $d['atendimentos'], $minutos($d['espera_media']), $d['vendas'], number_format($d['valor'], 2, ',', ''), $d['pessoas']];
        }
    } elseif ($exportar === 'vendas') {
        $linhas[] = ['Data', 'Resultado', 'Tipo / motivo', 'Contato', 'Canal', 'Descrição', 'Valor', 'Pessoas', 'Casa', 'Atendente', 'Situação'];
        foreach ($relatorio['vendas'] as $v) {
            $perdida = $v['resultado'] === 'perdida';
            $linhas[] = [date('d/m/Y H:i', strtotime($v['criado_em'])), $perdida ? 'Perdida' : 'Venda',
                $perdida ? (CRM_MOTIVOS_PERDA[$v['motivo']] ?? '') : (CRM_TIPOS_VENDA[$v['tipo']] ?? ''), crmRelNomeConversa($v),
                CRM_CANAIS[$v['canal']] ?? $v['canal'], (string) $v['descricao'], $perdida ? '' : number_format($v['valor_final'], 2, ',', ''),
                (string) $v['pessoas'], (string) $v['churrascaria'], (string) $v['funcionario_nome'],
                $perdida ? '' : ($v['cancelada'] ? 'Reserva cancelada (não conta)' : 'Vale')];
        }
    } else {
        $linhas[] = ['Início', 'Contato', 'Canal', 'Mensagens do cliente', 'Respostas', '1ª resposta (min, no horário)', '1ª resposta corrida (min)',
            'Quem respondeu primeiro', 'Atendente principal', 'Duração (min)'];
        foreach ($relatorio['atendimentos'] as $a) {
            $conversa = $relatorio['conversas'][$a['conversa_id']] ?? ['canal' => $a['canal'], 'contato_externo' => ''];
            $nomePessoa = fn (?string $chave) => $chave === null ? '' : ($geral['pessoas'][$chave]['nome'] ?? '');
            $linhas[] = [date('d/m/Y H:i', $a['inicio']), crmRelNomeConversa($conversa), CRM_CANAIS[$a['canal']] ?? $a['canal'], $a['entrada'], $a['saida'],
                $minutos($a['primeira_util'] === null ? null : (float) $a['primeira_util']), $minutos($a['primeira_real'] === null ? null : (float) $a['primeira_real']),
                $a['primeira_em'] === null ? 'Sem resposta' : $nomePessoa($a['primeira_autor']), $nomePessoa($a['principal']),
                $minutos((float) ($a['fim'] - $a['inicio']))];
        }
    }

    $arquivo = 'crm-' . $exportar . '-' . $periodo['de'] . ($periodo['ate'] !== $periodo['de'] ? '-a-' . $periodo['ate'] : '') . '.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $arquivo . '"');
    header('Cache-Control: no-store');
    $saida = fopen('php://output', 'w');
    fwrite($saida, "\xEF\xBB\xBF");
    foreach ($linhas as $linha) {
        // Texto que começa com = + - @ vira fórmula no Excel: prefixa com apóstrofo.
        fputcsv($saida, array_map(fn ($v) => is_string($v) && preg_match('/^[=+\-@]/', $v) ? "'" . $v : $v, $linha), ';');
    }
    fclose($saida);
    Logger::audit('crm_relatorio_exportado', ['tipo' => $exportar, 'de' => $periodo['de'], 'ate' => $periodo['ate']]);
    exit;
}

$reservasContatos = crmRelReservasDeContatos($pdo, $periodo, $casa);
$custo = crmRelCusto($pdo, $periodo);
$esperandoAgora = crmRelEsperandoAgora($pdo, 8);
$modoTeste = !crmWhatsappConfigurado() && !crmPaginaConfigurada();
$avisosTecnicos = crmVerAvisosTecnicos();
$nomeAtendente = $atendente !== '' ? $geral['pessoas'][$atendente]['nome'] : null;

/** Cartão de número com a variação contra o período anterior. */
function crmRelCartao(string $icone, string $rotulo, string $valor, string $detalhe = '', ?array $variacao = null, string $classe = ''): string
{
    $html = '<div class="crm-rel-cartao' . ($classe !== '' ? ' ' . $classe : '') . '">'
        . '<span class="crm-rel-cartao-rotulo"><i class="fa-solid ' . e($icone) . '" aria-hidden="true"></i> ' . e($rotulo) . '</span>'
        . '<strong>' . e($valor) . '</strong>';
    if ($variacao !== null) {
        $html .= '<span class="crm-rel-variacao crm-rel-variacao--' . e($variacao['classe']) . '" title="Comparado ao período anterior">' . e($variacao['texto']) . '</span>';
    }

    return $html . ($detalhe !== '' ? '<span class="crm-rel-cartao-detalhe">' . $detalhe . '</span>' : '') . '</div>';
}

$v = fn (string $chave, bool $menorMelhor = false) => crmRelVariacao(
    $cartoes[$chave] === null ? null : (float) $cartoes[$chave],
    $antes[$chave] === null ? null : (float) $antes[$chave],
    $menorMelhor
);

// Gráfico por dia (HTML/CSS, sem esticar o texto): barras de recebidas e respostas, com as vendas marcadas.
$dias = $relatorio['dias'];
$maiorDia = max(1, ...array_map(fn ($d) => max($d['recebidas'], $d['respostas']), array_values($dias)));
$passoRotulo = max(1, (int) ceil(count($dias) / 16));

// Mapa de calor: mensagens recebidas por dia da semana × hora.
$nomesSemana = ['Dom', 'Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb'];
$maiorHora = max(1, ...array_map('max', $relatorio['mapa_horas']));
$horasComMovimento = array_keys(array_filter(range(0, 23), fn ($h) => array_sum(array_column($relatorio['mapa_horas'], $h)) > 0));
$picos = [];
foreach ($relatorio['mapa_horas'] as $diaSemana => $horas) {
    foreach ($horas as $hora => $quantas) {
        if ($quantas > 0) {
            $picos[] = [$quantas, $diaSemana, $hora];
        }
    }
}
rsort($picos);
$picos = array_slice($picos, 0, 3);
$maiorEsperaHora = max(1, ...array_map(fn ($x) => (float) ($x ?? 0), $relatorio['espera_hora']));
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>CRM: relatórios - Churrascaria Pampulha</title>
    <link rel="stylesheet" href="style.css?v=<?= e(CRM_APP_VERSAO) ?>">
    <link rel="stylesheet" href="crm-relatorios.css?v=20261201-3">
    <?php include __DIR__ . '/pwa-head.php'; ?>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
</head>
<body class="pagina-crm-relatorios">
    <?php include __DIR__ . '/menu-crm.php'; ?>

    <section class="painel-reservas<?= temaCasaraoAtivo() ? ' painel-reservas--casarao' : '' ?>">
        <div class="container crm-config crm-relatorios">
            <div class="crm-topo">
                <?= crmTelaNavegacao('crm-relatorios.php') ?>
            </div>

            <div class="panel-header">
                <div class="panel-header-icon"><i class="fa-solid fa-chart-line"></i></div>
                <div>
                    <h2>Relatórios do CRM<?php if ($avisosTecnicos): ?> <span class="badge badge-info">Desenvolvedor</span><?php endif; ?></h2>
                    <p>Atendimento por pessoa, tempo de resposta, volume de mensagens, contatos atendidos e vendas fechadas pelas conversas.</p>
                </div>
            </div>

            <?php if ($modoTeste && $avisosTecnicos): ?>
                <p class="crm-faixa crm-faixa--aviso"><i class="fa-solid fa-flask"></i> <span><strong>Modo de teste:</strong> o CRM ainda não está ligado à Meta. Os números abaixo vêm das conversas de teste.</span></p>
            <?php endif; ?>

            <form method="GET" action="crm-relatorios.php" class="crm-rel-filtros reserva-form-card" id="crm-rel-filtros">
                <label class="crm-rel-campo"><span>Período</span>
                    <select name="periodo" id="crm-rel-periodo">
                        <?php foreach (CRM_REL_PERIODOS as $chave => $rotulo): ?>
                            <option value="<?= e($chave) ?>"<?= $periodo['chave'] === $chave ? ' selected' : '' ?>><?= e($rotulo) ?></option>
                        <?php endforeach; ?>
                    </select></label>
                <label class="crm-rel-campo crm-rel-datas"<?= $periodo['chave'] !== 'personalizado' ? ' hidden' : '' ?>><span>De</span><input type="date" name="de" value="<?= e($periodo['de']) ?>"></label>
                <label class="crm-rel-campo crm-rel-datas"<?= $periodo['chave'] !== 'personalizado' ? ' hidden' : '' ?>><span>Até</span><input type="date" name="ate" value="<?= e($periodo['ate']) ?>"></label>
                <label class="crm-rel-campo"><span>Canal</span>
                    <select name="canal">
                        <option value="">Todos</option>
                        <?php foreach (CRM_CANAIS as $chave => $rotulo): ?>
                            <option value="<?= e($chave) ?>"<?= $canal === $chave ? ' selected' : '' ?>><?= e($rotulo) ?></option>
                        <?php endforeach; ?>
                    </select></label>
                <label class="crm-rel-campo"><span>Atendente</span>
                    <select name="atendente">
                        <option value="">Toda a equipe</option>
                        <?php foreach ($geral['pessoas'] as $chave => $p): ?>
                            <option value="<?= e((string) $chave) ?>"<?= $atendente === (string) $chave ? ' selected' : '' ?>><?= e($p['nome']) ?></option>
                        <?php endforeach; ?>
                    </select></label>
                <button type="submit" class="btn btn-primary btn-sm crm-rel-aplicar"><i class="fa-solid fa-filter"></i> Ver</button>
                <div class="crm-rel-acoes">
                    <details class="crm-rel-exportar">
                        <summary class="btn btn-outline btn-sm"><i class="fa-solid fa-file-excel"></i> Exportar</summary>
                        <div class="crm-rel-exportar-menu">
                            <?php foreach (['atendentes' => 'Por atendente', 'dias' => 'Por dia', 'atendimentos' => 'Atendimentos (um por linha)', 'vendas' => 'Vendas e perdas'] as $tipo => $rotulo): ?>
                                <a href="crm-relatorios.php?<?= e(http_build_query($filtrosUrl + ['exportar' => $tipo])) ?>"><i class="fa-solid fa-download"></i> <?= e($rotulo) ?></a>
                            <?php endforeach; ?>
                        </div>
                    </details>
                    <button type="button" class="btn btn-outline btn-sm" onclick="window.print()"><i class="fa-solid fa-print"></i> Imprimir</button>
                </div>
            </form>

            <p class="crm-ajuda crm-rel-resumo">
                <strong><?= e($periodo['rotulo']) ?></strong>
                <?= $canal !== '' ? ' · ' . e(CRM_CANAIS[$canal]) : ' · todos os canais' ?>
                <?= $nomeAtendente !== null ? ' · <strong>' . e($nomeAtendente) . '</strong>' : '' ?>
                · vendas de <strong><?= e($casa ?? 'as duas casas') ?></strong> (troque no topo)
                · as setas comparam com <?= e($anterior['periodo']['rotulo']) ?>.
            </p>

            <h3 class="crm-rel-titulo"><i class="fa-solid fa-comments"></i> Volume</h3>
            <div class="crm-rel-cartoes">
                <?= crmRelCartao('fa-inbox', 'Mensagens recebidas', crmRelNumero($cartoes['recebidas']),
                    e(crmRelNumero($cartoes['fora_horario'])) . ' fora do horário · ' . e(crmRelNumero($cartoes['midias_recebidas'])) . ' com foto/áudio/arquivo', $v('recebidas')) ?>
                <?= crmRelCartao('fa-reply', 'Respostas da equipe', crmRelNumero($cartoes['respostas']),
                    e(crmRelNumero($cartoes['respostas_por_dia'], 1)) . ' por dia · ' . e(crmRelNumero($cartoes['automaticas'])) . ' automáticas e ' . e(crmRelNumero($cartoes['lote'])) . ' em envios à parte', $v('respostas')) ?>
                <?= crmRelCartao('fa-address-book', 'Contatos que escreveram', crmRelNumero($cartoes['contatos']),
                    e(crmRelNumero($cartoes['novos'])) . ' contato(s) novo(s)', $v('contatos')) ?>
                <?= crmRelCartao('fa-user-check', 'Contatos atendidos', crmRelNumero($cartoes['atendidos']),
                    e(crmRelNumero($cartoes['atendimentos'])) . ' atendimento(s) · <span class="' . ($cartoes['sem_resposta'] > 0 ? 'crm-rel-alerta' : '') . '">' . e(crmRelNumero($cartoes['sem_resposta'])) . ' sem resposta</span>', $v('atendidos')) ?>
            </div>

            <h3 class="crm-rel-titulo"><i class="fa-solid fa-stopwatch"></i> Tempo de atendimento</h3>
            <div class="crm-rel-cartoes">
                <?= crmRelCartao('fa-bolt', '1ª resposta (média)', crmRelDuracao($cartoes['primeira_media']),
                    'mediana ' . e(crmRelDuracao($cartoes['primeira_mediana'])) . ' · corrida ' . e(crmRelDuracao($cartoes['primeira_real'])), $v('primeira_media', true)) ?>
                <?= crmRelCartao('fa-hourglass-half', 'Demora média para responder', crmRelDuracao($cartoes['resposta_media']),
                    'mediana ' . e(crmRelDuracao($cartoes['resposta_mediana'])) . ' · corrida ' . e(crmRelDuracao($cartoes['resposta_real'])), $v('resposta_media', true)) ?>
                <?= crmRelCartao('fa-bullseye', 'Respondidas em até 15 min', crmRelPorcento($cartoes['pct_meta']),
                    e(crmRelPorcento($cartoes['pct_rapidas'])) . ' em até 5 min', $v('pct_meta')) ?>
                <?= crmRelCartao('fa-circle-check', 'Conversas encerradas', crmRelNumero($cartoes['encerradas']),
                    'pelo botão Encerrar', $v('encerradas')) ?>
            </div>

            <h3 class="crm-rel-titulo"><i class="fa-solid fa-sack-dollar"></i> Vendas</h3>
            <div class="crm-rel-cartoes">
                <?= crmRelCartao('fa-handshake', 'Vendas fechadas', crmRelNumero($cartoes['vendas']),
                    e(crmRelNumero($cartoes['pessoas_vendas'])) . ' pessoa(s)' . ($cartoes['canceladas'] > 0 ? ' · ' . e(crmRelNumero($cartoes['canceladas'])) . ' reserva(s) cancelada(s) fora da conta' : ''), $v('vendas'), 'crm-rel-cartao--destaque') ?>
                <?= crmRelCartao('fa-money-bill-wave', 'Valor vendido', crmRelDinheiro($cartoes['valor']),
                    'ticket médio ' . e($cartoes['ticket'] !== null ? crmRelDinheiro($cartoes['ticket']) : '---'), $v('valor')) ?>
                <?= crmRelCartao('fa-percent', 'Conversão', crmRelPorcento($cartoes['conversao']),
                    'vendas ÷ contatos atendidos', $v('conversao')) ?>
                <?= crmRelCartao('fa-circle-xmark', 'Vendas perdidas', crmRelNumero($cartoes['perdidas']),
                    $relatorio['vendas_resumo']['por_motivo'] !== [] ? 'mais comum: ' . e((string) array_search(max($relatorio['vendas_resumo']['por_motivo']), $relatorio['vendas_resumo']['por_motivo'], true)) : 'marcadas na ficha da conversa', $v('perdidas', true)) ?>
                <?php $pesqPeriodo = crmPesquisaResumo($pdo, $casa, $periodo['inicio'], $periodo['fim']); ?>
                <?= crmRelCartao('fa-star', 'Satisfação (pesquisa)', $pesqPeriodo['media'] !== null ? number_format($pesqPeriodo['media'], 1, ',', '.') . '/5' : '---',
                    e(crmRelNumero($pesqPeriodo['respondidas'])) . ' resposta(s) de ' . e(crmRelNumero($pesqPeriodo['enviadas'])) . ' · <a href="crm-envios.php?aba=pesquisa">' . e(crmRelNumero($pesqPeriodo['alertas_abertos'])) . ' alerta(s) aberto(s)</a>', null) ?>
                <?= crmRelCartao('fa-calendar-check', 'Reservas de quem conversou', crmRelNumero($reservasContatos['total']),
                    e(crmRelNumero($reservasContatos['pessoas'])) . ' pessoa(s) · ' . e(crmRelNumero($reservasContatos['pelo_crm'])) . ' feita(s) pelo CRM, o resto em outras telas') ?>
                <?= crmRelCartao('fa-receipt', 'Custo estimado da Meta', crmRelDinheiro($custo['total']),
                    e(crmRelNumero($custo['cobradas'])) . ' modelo(s) cobrado(s) · ' . e(crmRelDinheiro($custo['com_iof'])) . ' com IOF') ?>
            </div>

            <div class="crm-rel-grade">
                <div class="reserva-form-card crm-rel-bloco crm-rel-bloco--largo">
                    <h4><i class="fa-solid fa-chart-column"></i> Mensagens por dia</h4>
                    <?php if ($cartoes['recebidas'] + $cartoes['respostas'] === 0): ?>
                        <p class="crm-vazio">Nenhuma mensagem no período.</p>
                    <?php else: ?>
                        <div class="crm-rel-legenda"><span class="crm-rel-leg crm-rel-leg--recebidas">Recebidas</span><span class="crm-rel-leg crm-rel-leg--respostas">Respostas</span><span class="crm-rel-leg crm-rel-leg--vendas">Dia com venda</span></div>
                        <div class="crm-rel-grafico-rolagem">
                            <div class="crm-rel-grafico" role="img" aria-label="Mensagens recebidas e respostas por dia" style="min-width: <?= min(1200, count($dias) * 16 + 40) ?>px">
                                <div class="crm-rel-escala" aria-hidden="true">
                                    <span style="bottom: 100%"><?= crmRelNumero($maiorDia) ?></span>
                                    <?php if ($maiorDia >= 2): ?><span style="bottom: 50%"><?= crmRelNumero($maiorDia / 2, $maiorDia % 2 ? 1 : 0) ?></span><?php endif; ?>
                                    <span class="crm-rel-escala-base" style="bottom: 0">0</span>
                                </div>
                                <div class="crm-rel-colunas">
                                    <?php $i = 0; foreach ($dias as $dia => $d): ?>
                                        <?php
                                        $titulo = date('d/m', strtotime($dia)) . ': ' . $d['recebidas'] . ' recebida(s), ' . $d['respostas'] . ' resposta(s), ' . $d['atendidos'] . ' contato(s) atendido(s)'
                                            . ($d['espera_media'] !== null ? ', resposta média ' . crmRelDuracao($d['espera_media']) : '') . ($d['vendas'] > 0 ? ', ' . $d['vendas'] . ' venda(s) (' . crmRelDinheiro($d['valor']) . ')' : '');
                                        $pRec = round($d['recebidas'] / $maiorDia * 100, 1);
                                        $pResp = round($d['respostas'] / $maiorDia * 100, 1);
                                        ?>
                                        <div class="crm-rel-dia" title="<?= e($titulo) ?>">
                                            <div class="crm-rel-dia-barras">
                                                <?php if ($d['vendas'] > 0): ?><span class="crm-rel-ponto-venda"></span><?php endif; ?>
                                                <i class="crm-rel-barra crm-rel-barra--recebidas<?= $d['recebidas'] > 0 ? '' : ' crm-rel-barra--zero' ?>" style="height: <?= $pRec ?>%"></i>
                                                <i class="crm-rel-barra crm-rel-barra--respostas<?= $d['respostas'] > 0 ? '' : ' crm-rel-barra--zero' ?>" style="height: <?= $pResp ?>%"></i>
                                            </div>
                                            <div class="crm-rel-dia-rotulo"><?php if ($i % $passoRotulo === 0): ?><?= e(date('d/m', strtotime($dia))) ?><small><?= e($nomesSemana[(int) date('w', strtotime($dia))]) ?></small><?php endif; ?></div>
                                        </div>
                                    <?php $i++; endforeach; ?>
                                </div>
                            </div>
                        </div>
                        <p class="crm-ajuda">Passe o mouse num dia para ver os números. Maior dia: <?= crmRelNumero($maiorDia) ?> <?= $maiorDia == 1 ? 'mensagem' : 'mensagens' ?>.</p>
                    <?php endif; ?>
                </div>

                <div class="reserva-form-card crm-rel-bloco">
                    <h4><i class="fa-regular fa-hourglass-half"></i> Esperando resposta agora</h4>
                    <?php if ($esperandoAgora === []): ?>
                        <p class="crm-vazio"><i class="fa-solid fa-circle-check"></i> Ninguém esperando.</p>
                    <?php else: ?>
                        <ul class="crm-rel-espera">
                            <?php foreach ($esperandoAgora as $c): ?>
                                <li>
                                    <a href="crm.php?c=<?= (int) $c['id'] ?>">
                                        <?= crmSeloCanal((string) $c['canal'], false) ?>
                                        <span class="crm-rel-espera-nome"><?= e(crmRelNomeConversa($c)) ?><?= $c['responsavel_nome'] ? '<small> · ' . e($c['responsavel_nome']) . '</small>' : '' ?></span>
                                        <span class="crm-selo crm-selo--espera">há <?= e(crmTempoDesde($c['ultima_msg_cliente_em'])) ?></span>
                                    </a>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </div>
            </div>

            <div class="reserva-form-card crm-rel-bloco">
                <h4><i class="fa-solid fa-users"></i> Por atendente</h4>
                <?php if ($geral['pessoas'] === []): ?>
                    <p class="crm-vazio">Ninguém respondeu pelo CRM no período.</p>
                <?php else: ?>
                    <div class="crm-tabela-rolagem">
                        <table class="crm-tabela crm-rel-tabela">
                            <thead>
                                <tr>
                                    <th>Atendente</th>
                                    <th title="Mensagens enviadas (sem as automáticas e os envios em lote)">Mensagens</th>
                                    <th title="Conversas diferentes em que a pessoa escreveu">Conversas</th>
                                    <th title="Atendimentos em que a pessoa mais respondeu">Atendimentos</th>
                                    <th title="Média da primeira resposta dos atendimentos que a pessoa abriu (no horário de atendimento)">1ª resposta</th>
                                    <th title="Demora média para responder o cliente (no horário de atendimento); entre parênteses, a mediana">Demora média</th>
                                    <th title="Respostas dadas em até 15 minutos">Até 15 min</th>
                                    <th title="Soma dos trechos em que a pessoa estava respondendo (mensagens e notas com menos de 10 min entre si)">Tempo ativo</th>
                                    <th title="Do primeiro contato do cliente à última mensagem, nos atendimentos em que a pessoa foi a principal">Duração média</th>
                                    <th>Encerradas</th>
                                    <th>Vendas</th>
                                    <th>Valor</th>
                                    <th title="Vendas ÷ conversas atendidas">Conversão</th>
                                    <th>Perdidas</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php
                                $somaTempoAtivo = 0;
                                $maiorMensagens = max(1, ...array_column($geral['pessoas'], 'mensagens'));
                                foreach ($geral['pessoas'] as $chave => $p):
                                    $somaTempoAtivo += $chave === CRM_ATENDENTE_CELULAR ? 0 : $p['tempo_ativo'];
                                    ?>
                                    <tr class="<?= $atendente === (string) $chave ? 'is-atual' : '' ?>">
                                        <td><a href="crm-relatorios.php?<?= e(http_build_query(array_merge($filtrosUrl, ['atendente' => (string) $chave]))) ?>" title="Ver só esta pessoa"><?= e($p['nome']) ?></a></td>
                                        <td class="crm-rel-num"><span class="crm-rel-mini-barra" style="--valor: <?= round($p['mensagens'] / $maiorMensagens * 100) ?>%"></span><?= crmRelNumero($p['mensagens']) ?></td>
                                        <td class="crm-rel-num"><?= crmRelNumero($p['conversas']) ?></td>
                                        <td class="crm-rel-num"><?= crmRelNumero($p['atendimentos']) ?></td>
                                        <td class="crm-rel-num"><?= e(crmRelDuracao($p['primeira_media'])) ?></td>
                                        <td class="crm-rel-num"><?= e(crmRelDuracao($p['media_util'])) ?><?= $p['mediana_util'] !== null ? ' <small>(' . e(crmRelDuracao($p['mediana_util'])) . ')</small>' : '' ?></td>
                                        <td class="crm-rel-num"><?= e(crmRelPorcento($p['pct_meta'])) ?></td>
                                        <td class="crm-rel-num"><?= $chave === CRM_ATENDENTE_CELULAR ? '<small>não medido</small>' : e(crmRelDuracao((float) $p['tempo_ativo'])) ?></td>
                                        <td class="crm-rel-num"><?= e(crmRelDuracao($p['duracao_media'])) ?></td>
                                        <td class="crm-rel-num"><?= crmRelNumero($p['encerradas']) ?></td>
                                        <td class="crm-rel-num"><strong><?= crmRelNumero($p['vendas']) ?></strong></td>
                                        <td class="crm-rel-num"><?= e(crmRelDinheiro($p['valor'])) ?></td>
                                        <td class="crm-rel-num"><?= e(crmRelPorcento($p['conversao'])) ?></td>
                                        <td class="crm-rel-num"><?= crmRelNumero($p['perdidas']) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                            <tfoot>
                                <tr>
                                    <th>Equipe</th>
                                    <th class="crm-rel-num"><?= crmRelNumero(array_sum(array_column($geral['pessoas'], 'mensagens'))) ?></th>
                                    <th class="crm-rel-num"><?= crmRelNumero($geral['cartoes']['atendidos']) ?></th>
                                    <th class="crm-rel-num"><?= crmRelNumero($geral['cartoes']['atendimentos']) ?></th>
                                    <th class="crm-rel-num"><?= e(crmRelDuracao($geral['cartoes']['primeira_media'])) ?></th>
                                    <th class="crm-rel-num"><?= e(crmRelDuracao($geral['cartoes']['resposta_media'])) ?></th>
                                    <th class="crm-rel-num"><?= e(crmRelPorcento($geral['cartoes']['pct_meta'])) ?></th>
                                    <th class="crm-rel-num"><?= e(crmRelDuracao((float) $somaTempoAtivo)) ?></th>
                                    <th></th>
                                    <th class="crm-rel-num"><?= crmRelNumero($geral['cartoes']['encerradas']) ?></th>
                                    <th class="crm-rel-num"><?= crmRelNumero($geral['cartoes']['vendas']) ?></th>
                                    <th class="crm-rel-num"><?= e(crmRelDinheiro($geral['cartoes']['valor'])) ?></th>
                                    <th class="crm-rel-num"><?= e(crmRelPorcento($geral['cartoes']['conversao'])) ?></th>
                                    <th class="crm-rel-num"><?= crmRelNumero($geral['cartoes']['perdidas']) ?></th>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                    <p class="crm-ajuda">Clique num nome para ver o relatório só dessa pessoa. Passe o mouse no título da coluna para ver como ela é calculada.</p>
                <?php endif; ?>
            </div>

            <div class="crm-rel-grade">
                <div class="reserva-form-card crm-rel-bloco crm-rel-bloco--largo">
                    <h4><i class="fa-solid fa-fire"></i> Horários de pico (mensagens recebidas)</h4>
                    <?php if ($horasComMovimento === []): ?>
                        <p class="crm-vazio">Nenhuma mensagem recebida no período.</p>
                    <?php else: ?>
                        <?php $primeiraHora = min($horasComMovimento); $ultimaHora = max($horasComMovimento); ?>
                        <div class="crm-tabela-rolagem">
                            <table class="crm-rel-calor" aria-label="Mensagens recebidas por dia da semana e hora">
                                <thead><tr><th></th><?php for ($h = $primeiraHora; $h <= $ultimaHora; $h++): ?><th><?= $h ?>h</th><?php endfor; ?></tr></thead>
                                <tbody>
                                    <?php foreach ([1, 2, 3, 4, 5, 6, 0] as $diaSemana): ?>
                                        <tr><th><?= e($nomesSemana[$diaSemana]) ?></th>
                                            <?php for ($h = $primeiraHora; $h <= $ultimaHora; $h++): $q = $relatorio['mapa_horas'][$diaSemana][$h]; ?>
                                                <td style="--calor: <?= round($q / $maiorHora, 2) ?>" title="<?= e($nomesSemana[$diaSemana] . ' ' . $h . 'h: ' . $q . ' mensagem(ns)') ?>"><?= $q > 0 ? $q : '' ?></td>
                                            <?php endfor; ?>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        <?php if ($picos !== []): ?>
                            <p class="crm-ajuda">Mais movimento: <?= e(implode(', ', array_map(fn ($p) => $nomesSemana[$p[1]] . ' às ' . $p[2] . 'h (' . $p[0] . ')', $picos))) ?>. Bom para montar a escala de quem atende.</p>
                        <?php endif; ?>
                        <h5 class="crm-rel-subtitulo">Demora média para responder, pela hora em que o cliente escreveu</h5>
                        <div class="crm-rel-horas">
                            <?php for ($h = $primeiraHora; $h <= $ultimaHora; $h++): $espera = $relatorio['espera_hora'][$h]; ?>
                                <div class="crm-rel-hora" title="<?= e($h . 'h: ' . crmRelDuracao($espera)) ?>">
                                    <span class="crm-rel-hora-barra<?= $espera !== null && $espera > CRM_REL_META_RESPOSTA ? ' is-lenta' : '' ?>" style="--valor: <?= $espera === null ? 0 : max(3, round($espera / $maiorEsperaHora * 100)) ?>%"></span>
                                    <span class="crm-rel-hora-rotulo"><?= $h ?>h</span>
                                </div>
                            <?php endfor; ?>
                        </div>
                        <p class="crm-ajuda">Barras vermelhas: média acima de 15 minutos.</p>
                    <?php endif; ?>
                </div>

                <div class="reserva-form-card crm-rel-bloco">
                    <h4><i class="fa-solid fa-tower-broadcast"></i> Por canal</h4>
                    <div class="crm-tabela-rolagem">
                    <table class="crm-tabela crm-rel-tabela">
                        <thead><tr><th>Canal</th><th>Recebidas</th><th>Respostas</th><th>Atendidos</th><th>Demora</th><th>Vendas</th></tr></thead>
                        <tbody>
                            <?php foreach ($relatorio['canais'] as $chave => $c): ?>
                                <?php if ($canal !== '' && $canal !== $chave) continue; ?>
                                <tr>
                                    <td><?= crmSeloCanal($chave) ?></td>
                                    <td class="crm-rel-num"><?= crmRelNumero($c['recebidas']) ?></td>
                                    <td class="crm-rel-num"><?= crmRelNumero($c['respostas']) ?></td>
                                    <td class="crm-rel-num"><?= crmRelNumero($c['atendidos']) ?></td>
                                    <td class="crm-rel-num"><?= e(crmRelDuracao($c['espera_media'])) ?></td>
                                    <td class="crm-rel-num"><?= crmRelNumero($c['vendas']) ?><?= $c['valor'] > 0 ? '<br><small>' . e(crmRelDinheiro($c['valor'])) . '</small>' : '' ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                    </div>
                    <?php $resumoVendas = $relatorio['vendas_resumo']; ?>
                    <?php if ($resumoVendas['por_tipo'] !== []): ?>
                        <h5 class="crm-rel-subtitulo">Vendas por tipo</h5>
                        <ul class="crm-rel-lista-barras">
                            <?php $maiorTipo = max(array_column($resumoVendas['por_tipo'], 'quantidade')); ?>
                            <?php foreach ($resumoVendas['por_tipo'] as $tipo => $t): ?>
                                <li><span><?= e($tipo) ?></span><span class="crm-rel-mini-barra" style="--valor: <?= round($t['quantidade'] / $maiorTipo * 100) ?>%"></span><strong><?= $t['quantidade'] ?></strong><small><?= e(crmRelDinheiro($t['valor'])) ?></small></li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                    <?php if (count($resumoVendas['por_casa']) > 1): ?>
                        <h5 class="crm-rel-subtitulo">Vendas por casa</h5>
                        <ul class="crm-rel-lista-barras">
                            <?php $maiorCasa = max(array_column($resumoVendas['por_casa'], 'quantidade')); ?>
                            <?php foreach ($resumoVendas['por_casa'] as $nomeCasa => $t): ?>
                                <li><span><?= e($nomeCasa) ?></span><span class="crm-rel-mini-barra" style="--valor: <?= round($t['quantidade'] / $maiorCasa * 100) ?>%"></span><strong><?= $t['quantidade'] ?></strong><small><?= e(crmRelDinheiro($t['valor'])) ?></small></li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                    <?php if ($resumoVendas['por_motivo'] !== []): ?>
                        <h5 class="crm-rel-subtitulo">Motivos das perdas</h5>
                        <ul class="crm-rel-lista-barras">
                            <?php arsort($resumoVendas['por_motivo']); $maiorMotivo = max($resumoVendas['por_motivo']); ?>
                            <?php foreach ($resumoVendas['por_motivo'] as $motivo => $quantas): ?>
                                <li><span><?= e($motivo) ?></span><span class="crm-rel-mini-barra crm-rel-mini-barra--perda" style="--valor: <?= round($quantas / $maiorMotivo * 100) ?>%"></span><strong><?= $quantas ?></strong></li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </div>
            </div>

            <div class="reserva-form-card crm-rel-bloco">
                <h4><i class="fa-solid fa-handshake"></i> Vendas e perdas do período</h4>
                <?php if ($relatorio['vendas'] === []): ?>
                    <p class="crm-vazio">Nenhum resultado registrado. As reservas criadas pelo CRM entram sozinhas; eventos e orçamentos são registrados em "Resultado da conversa", na ficha de cada conversa.</p>
                <?php else: ?>
                    <div class="crm-tabela-rolagem">
                        <table class="crm-tabela crm-rel-tabela">
                            <thead><tr><th>Data</th><th>Contato</th><th>Resultado</th><th>Descrição</th><th>Valor</th><th>Pessoas</th><th>Atendente</th><th></th></tr></thead>
                            <tbody>
                                <?php foreach (array_slice($relatorio['vendas'], 0, 200) as $venda): ?>
                                    <?php $perdida = $venda['resultado'] === 'perdida'; ?>
                                    <tr class="<?= $venda['cancelada'] || $perdida ? 'crm-rel-linha-fraca' : '' ?>">
                                        <td><?= e(crmFormatarDataHora($venda['criado_em'], true)) ?></td>
                                        <td><?= crmSeloCanal((string) $venda['canal'], false) ?> <?= e(crmRelNomeConversa($venda)) ?></td>
                                        <td>
                                            <?php if ($perdida): ?>
                                                <span class="crm-selo crm-selo--vermelho">Perdida</span> <?= e(CRM_MOTIVOS_PERDA[$venda['motivo']] ?? 'Outro motivo') ?>
                                            <?php else: ?>
                                                <span class="crm-selo crm-selo--<?= $venda['cancelada'] ? 'cinza' : 'verde' ?>"><?= $venda['cancelada'] ? 'Cancelada' : 'Venda' ?></span> <?= e(CRM_TIPOS_VENDA[$venda['tipo']] ?? 'Outra venda') ?>
                                            <?php endif; ?>
                                        </td>
                                        <td class="crm-tabela-texto"><?= e((string) $venda['descricao']) ?><?= $venda['churrascaria'] ? '<br><small>' . e($venda['churrascaria']) . '</small>' : '' ?></td>
                                        <td class="crm-rel-num"><?= $perdida ? '' : ($venda['valor_final'] > 0 ? e(crmRelDinheiro($venda['valor_final'])) : '<small>a definir</small>') ?></td>
                                        <td class="crm-rel-num"><?= $venda['pessoas'] ? (int) $venda['pessoas'] : '' ?></td>
                                        <td><?= e((string) ($venda['funcionario_nome'] ?: '---')) ?></td>
                                        <td><?php if ($venda['conversa_id']): ?><a class="crm-link-conversa" href="crm.php?c=<?= (int) $venda['conversa_id'] ?>&amp;ficha=1#crm-resultado" title="Abrir a conversa"><i class="fa-solid fa-comments"></i><span class="sr-only">Abrir a conversa</span></a><?php elseif ($venda['oportunidade_id']): ?><a class="crm-link-conversa" href="crm-funil.php?editar=<?= (int) $venda['oportunidade_id'] ?>" title="Abrir no funil"><i class="fa-solid fa-filter-circle-dollar"></i><span class="sr-only">Abrir no funil</span></a><?php endif; ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php if (count($relatorio['vendas']) > 200): ?><p class="crm-ajuda">Mostrando 200 de <?= count($relatorio['vendas']) ?>. Use "Exportar &gt; Vendas e perdas" para ver todas.</p><?php endif; ?>
                <?php endif; ?>
            </div>

            <details class="reserva-form-card crm-rel-bloco crm-rel-dias">
                <summary><h4><i class="fa-solid fa-table"></i> Tabela por dia</h4></summary>
                <div class="crm-tabela-rolagem">
                    <table class="crm-tabela crm-rel-tabela">
                        <thead><tr><th>Dia</th><th>Recebidas</th><th>Respostas</th><th>Contatos</th><th>Atendidos</th><th>Novos</th><th>Atendimentos</th><th>Demora média</th><th>Vendas</th><th>Valor</th></tr></thead>
                        <tbody>
                            <?php foreach (array_reverse($dias, true) as $dia => $d): ?>
                                <tr>
                                    <td><?= e($nomesSemana[(int) date('w', strtotime($dia))] . ' ' . date('d/m', strtotime($dia))) ?></td>
                                    <td class="crm-rel-num"><?= $d['recebidas'] ?></td>
                                    <td class="crm-rel-num"><?= $d['respostas'] ?></td>
                                    <td class="crm-rel-num"><?= $d['contatos'] ?></td>
                                    <td class="crm-rel-num"><?= $d['atendidos'] ?></td>
                                    <td class="crm-rel-num"><?= $d['novos'] ?></td>
                                    <td class="crm-rel-num"><?= $d['atendimentos'] ?></td>
                                    <td class="crm-rel-num"><?= e(crmRelDuracao($d['espera_media'])) ?></td>
                                    <td class="crm-rel-num"><?= $d['vendas'] ?></td>
                                    <td class="crm-rel-num"><?= $d['valor'] > 0 ? e(crmRelDinheiro($d['valor'])) : '' ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </details>

            <details class="reserva-form-card crm-rel-bloco crm-rel-como">
                <summary><h4><i class="fa-solid fa-circle-question"></i> Como os números são calculados</h4></summary>
                <ul>
                    <li><strong>Resposta</strong>: mensagem enviada por uma pessoa, pelo CRM ou pelo celular/caixa da Meta. Não contam as automáticas (fora do horário, confirmação pelo botão), os envios em lote (lembretes, parabéns, campanhas) e as que falharam.</li>
                    <li><strong>Demora para responder</strong>: da primeira mensagem do cliente ainda sem resposta até a resposta seguinte. O número principal conta <strong>só o horário de atendimento</strong> (CRM &gt; Ajustes do CRM): quem escreve às 3h da manhã e recebe resposta às 11h05 esperou 5 min. "Corrida" é o tempo de relógio.</li>
                    <li><strong>Atendimento</strong>: começa quando o cliente escreve pela primeira vez ou depois de 12 h sem mensagens na conversa. A <strong>1ª resposta</strong> é a primeira resposta de cada atendimento; o <strong>atendente principal</strong> é quem mais respondeu nele.</li>
                    <li><strong>Contatos atendidos</strong>: conversas diferentes que receberam pelo menos uma resposta no período. <strong>Sem resposta</strong>: atendimentos do período em que ninguém respondeu.</li>
                    <li><strong>Tempo ativo</strong>: soma dos trechos em que a pessoa estava respondendo (mensagens e notas com menos de 10 min entre elas; cada trecho conta pelo menos 1 min). É uma estimativa do tempo dedicado ao CRM.</li>
                    <li><strong>Vendas</strong>: a reserva criada pela conversa entra sozinha, com o valor da reserva (quando preenchido); se ela for cancelada depois, sai da conta. Eventos, orçamentos e outras vendas são registrados na ficha da conversa, em "Resultado da conversa", e contam para quem registrou. <strong>Conversão</strong> = vendas ÷ contatos atendidos.</li>
                    <li><strong>Reservas de quem conversou</strong>: reservas criadas no período, em qualquer tela, por um telefone que escreveu ao CRM nos 7 dias anteriores.</li>
                    <li>Encerradas e assumidas passaram a ser registradas em 01/12/2026; antes disso não aparecem.</li>
                </ul>
            </details>
        </div>
    </section>

    <script>
    (function () {
        var periodo = document.getElementById('crm-rel-periodo');
        var datas = document.querySelectorAll('.crm-rel-datas');
        var form = document.getElementById('crm-rel-filtros');
        if (!periodo || !form) return;
        periodo.addEventListener('change', function () {
            var livre = periodo.value === 'personalizado';
            datas.forEach(function (campo) { campo.hidden = !livre; });
            if (!livre) form.submit(); // períodos prontos já aplicam
        });
        form.querySelectorAll('select[name="canal"], select[name="atendente"]').forEach(function (select) {
            select.addEventListener('change', function () { form.submit(); });
        });
    })();
    </script>
    <?php renderizarControleSessao(); ?>
</body>
</html>
