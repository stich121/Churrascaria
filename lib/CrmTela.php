<?php
// Pedaços de HTML do CRM (lista de conversas, histórico de mensagens e selos). Ficam aqui porque
// crm.php desenha a lista e as mensagens na página inteira e também na atualização automática (?parcial=1).
// Todo texto vindo da Meta ou do cliente passa por e() antes de ir para a tela.

/** Endereço do crm.php mantendo os filtros da lista. */
function crmUrl(array $filtros, array $extra = []): string
{
    $parametros = array_filter(array_merge($filtros, $extra), fn ($v) => $v !== '' && $v !== null && $v !== 0);

    return 'crm.php' . ($parametros !== [] ? '?' . http_build_query($parametros) : '');
}

function crmSeloCanal(string $canal, bool $comTexto = true): string
{
    $icone = CRM_ICONES_CANAL[$canal] ?? 'fa-solid fa-comment';
    $rotulo = CRM_CANAIS[$canal] ?? $canal;

    return '<span class="crm-canal crm-canal--' . e($canal) . '" title="' . e($rotulo) . '"><i class="' . e($icone) . '" aria-hidden="true"></i>'
        . ($comTexto ? ' ' . e($rotulo) : '<span class="sr-only">' . e($rotulo) . '</span>') . '</span>';
}

function crmNomeConversa(array $conversa): string
{
    $nome = trim((string) ($conversa['cliente_nome'] ?? '')) !== '' ? $conversa['cliente_nome'] : $conversa['nome_contato'];
    if (trim((string) $nome) !== '') {
        return (string) $nome;
    }
    if (!empty($conversa['telefone'])) {
        return (string) $conversa['telefone'];
    }
    if (!empty($conversa['usuario_social'])) {
        return '@' . $conversa['usuario_social'];
    }

    return 'Contato sem nome';
}

function crmSeloEtiqueta(array $etiqueta): string
{
    $cor = preg_match('/^#[0-9a-fA-F]{6}$/', (string) $etiqueta['cor']) ? $etiqueta['cor'] : '#8b2e2e';

    return '<span class="crm-etiqueta" style="--etiqueta-cor: ' . e($cor) . '">' . e($etiqueta['nome']) . '</span>';
}

/** O cliente escreveu por último e ninguém da equipe respondeu depois (conversa aberta, sem descadastro). */
function crmConversaAguardando(array $conversa): bool
{
    $cliente = $conversa['ultima_msg_cliente_em'] ?? null;
    $equipe = $conversa['ultima_msg_equipe_em'] ?? null;

    return $conversa['estado'] === 'aberta' && empty($conversa['descadastrado']) && $cliente !== null
        && ($equipe === null || $equipe < $cliente);
}

/** "agora", "12 min", "3 h" ou "2 dias". */
function crmTempoDesde(?string $dataHora): string
{
    $segundos = crmSegundosDesde($dataHora);
    if ($segundos === null || $segundos < 60) {
        return 'agora';
    }
    if ($segundos < 3600) {
        return intdiv($segundos, 60) . ' min';
    }
    if ($segundos < 86400) {
        return intdiv($segundos, 3600) . ' h';
    }
    $dias = intdiv($segundos, 86400);

    return $dias . ($dias === 1 ? ' dia' : ' dias');
}

/**
 * Selos de aniversário (até 7 dias) e de reserva próxima de uma conversa ligada a cliente/telefone.
 * $reservasProximas: crmMapaReservasProximas() (chave do telefone => reserva).
 */
function crmSelosCliente(array $conversa, array $reservasProximas, bool $completo = false): string
{
    $html = '';
    $aniversario = crmAniversario($conversa['cliente_nascimento'] ?? null);
    if ($aniversario !== null && $aniversario['dias'] <= 7) {
        $html .= '<span class="crm-selo crm-selo--aniversario' . ($aniversario['dias'] === 0 ? ' crm-selo--destaque' : '') . '" title="Aniversário em ' . e($aniversario['data']) . '">'
            . '<i class="fa-solid fa-cake-candles" aria-hidden="true"></i> ' . e(crmTextoAniversario($aniversario))
            . ($completo && $aniversario['idade'] !== null ? ' (' . $aniversario['idade'] . ' anos)' : '') . '</span>';
    }

    $telefone = (string) (($conversa['cliente_telefone'] ?? '') !== '' ? $conversa['cliente_telefone'] : ($conversa['canal'] === 'whatsapp' ? $conversa['contato_externo'] : ''));
    $chave = $telefone !== '' ? crmChaveTelefone($telefone) : null;
    $reserva = $chave !== null ? ($reservasProximas[$chave] ?? null) : null;
    if ($reserva !== null) {
        $confirmada = $reserva['confirmacao'] === 'Confirmado';
        $html .= '<span class="crm-selo crm-selo--reserva" title="' . e(crmTextoReserva($reserva) . ($confirmada ? ' (confirmada)' : ' (confirmação pendente)')) . '">'
            . '<i class="fa-solid ' . ($confirmada ? 'fa-calendar-check' : 'fa-calendar-day') . '" aria-hidden="true"></i> Reserva ' . e(crmQuandoReserva($reserva))
            . ($completo ? ' · ' . (int) $reserva['pessoas'] . ' p.' . ($confirmada ? ' · confirmada' : ' · a confirmar') : '') . '</span>';
    }

    return $html;
}

/** A lista de conversas (coluna da esquerda). */
function crmTelaLista(array $conversas, array $etiquetasPorConversa, ?int $selecionada, array $filtros, array $reservasProximas = []): string
{
    if ($conversas === []) {
        $temFiltro = ($filtros['busca'] ?? '') !== '' || ($filtros['canal'] ?? '') !== '' || !empty($filtros['etiqueta']) || ($filtros['aba'] ?? '') !== '';
        $texto = ($filtros['aba'] ?? '') === 'aguardando'
            ? 'Ninguém esperando resposta. Tudo em dia!'
            : ($temFiltro ? 'Nenhuma conversa para os filtros atuais.' : 'Nenhuma conversa ainda. Quando alguém escrever no WhatsApp, Messenger ou Instagram, aparece aqui.');

        return '<p class="crm-vazio">' . e($texto) . '</p>';
    }

    $html = '<ul class="crm-lista-itens">';
    foreach ($conversas as $conversa) {
        $id = (int) $conversa['id'];
        $aguardando = crmConversaAguardando($conversa);
        $classes = 'crm-item' . ($id === $selecionada ? ' is-atual' : '') . (!empty($conversa['fora_do_filtro']) ? ' crm-item--fora' : '') . ((int) $conversa['nao_lidas'] > 0 ? ' crm-item--nao-lida' : '');
        $html .= '<li><a class="' . $classes . '" data-conversa="' . $id . '" href="' . e(crmUrl($filtros, ['c' => $id])) . '"' . ($id === $selecionada ? ' aria-current="true"' : '') . '>';
        $html .= '<span class="crm-item-topo">' . crmSeloCanal($conversa['canal'], false)
            . '<strong class="crm-item-nome">' . e(crmNomeConversa($conversa)) . '</strong>'
            . '<span class="crm-item-hora">' . e(crmFormatarDataHora($conversa['ultima_msg_em'], true)) . '</span></span>';
        $html .= '<span class="crm-item-previa">' . e($conversa['ultima_msg_previa'] !== '' ? $conversa['ultima_msg_previa'] : '---') . '</span>';
        $html .= '<span class="crm-item-selos">';
        if (!empty($conversa['fora_do_filtro'])) {
            $html .= '<span class="crm-selo crm-selo--fora" title="Esta conversa está aberta, mas não entra no filtro escolhido. Ela sai da lista quando você abrir outra ou voltar ao Início.">'
                . '<i class="fa-solid fa-thumbtack" aria-hidden="true"></i> Aberta agora · fora deste filtro</span>';
        }
        if ((int) $conversa['nao_lidas'] > 0) {
            $html .= '<span class="crm-nao-lidas" title="Não lidas">' . (int) $conversa['nao_lidas'] . '<span class="sr-only"> não lidas</span></span>';
        }
        if ($aguardando) {
            $html .= '<span class="crm-selo crm-selo--espera" title="O cliente escreveu e ainda não teve resposta"><i class="fa-regular fa-hourglass-half" aria-hidden="true"></i> Aguardando há ' . e(crmTempoDesde($conversa['ultima_msg_cliente_em'])) . '</span>';
        }
        if ($conversa['estado'] === 'encerrada') {
            $html .= '<span class="crm-selo crm-selo--cinza"><i class="fa-solid fa-circle-check" aria-hidden="true"></i> Encerrada</span>';
        }
        if (!empty($conversa['descadastrado'])) {
            $html .= '<span class="crm-selo crm-selo--vermelho"><i class="fa-solid fa-ban" aria-hidden="true"></i> Descadastrado</span>';
        }
        if (!empty($conversa['cliente_id'])) {
            $html .= '<span class="crm-selo crm-selo--verde"><i class="fa-solid fa-user-check" aria-hidden="true"></i> Cliente</span>';
        }
        $html .= crmSelosCliente($conversa, $reservasProximas);
        foreach ($etiquetasPorConversa[$id] ?? [] as $etiqueta) {
            $html .= crmSeloEtiqueta($etiqueta);
        }
        $html .= '</span></a></li>';
    }

    return $html . '</ul>';
}

/** Texto da mensagem com quebras de linha e links clicáveis (depois de escapar). */
function crmTextoMensagem(?string $texto): string
{
    $seguro = e($texto);
    $comLinks = preg_replace(
        '~https?://[^\s<]+~u',
        '<a href="$0" target="_blank" rel="noopener noreferrer nofollow">$0</a>',
        $seguro
    ) ?? $seguro;

    return nl2br($comLinks, false);
}

function crmStatusMensagem(array $mensagem): string
{
    $status = [
        'enviando' => ['fa-regular fa-clock', 'Enviando'],
        'enviada' => ['fa-solid fa-check', 'Enviada'],
        'entregue' => ['fa-solid fa-check-double', 'Entregue'],
        'lida' => ['fa-solid fa-check-double crm-lida', 'Lida'],
        'falhou' => ['fa-solid fa-circle-exclamation crm-falhou', 'Não enviada'],
        'simulada' => ['fa-solid fa-flask', 'Simulada (modo de teste: nada saiu para a Meta)'],
    ][$mensagem['status']] ?? null;

    if ($status === null) {
        return '';
    }

    return '<i class="' . $status[0] . '" title="' . e($status[1]) . '" aria-hidden="true"></i><span class="sr-only">' . e($status[1]) . '</span>';
}

function crmMidiaMensagem(array $mensagem): string
{
    $url = 'crm-midia.php?m=' . (int) $mensagem['id'];
    $tipo = (string) $mensagem['midia_tipo'];
    $deQuem = $mensagem['direcao'] === 'saida' ? 'enviada' : 'recebida';
    $indisponivel = 'expirou na Meta ou o CRM está em modo de teste';

    if ($tipo === 'sticker') {
        return '<img src="' . e($url) . '" class="crm-figurinha" alt="Figurinha ' . $deQuem . '" loading="lazy" width="150" height="150"'
            . ' data-falha="Figurinha indisponível (' . $indisponivel . ')">';
    }
    if ($tipo === 'image') {
        return '<a href="' . e($url) . '" target="_blank" rel="noopener" class="crm-midia-imagem" data-ampliar title="Clique para ampliar">'
            . '<img src="' . e($url) . '" alt="Imagem ' . $deQuem . '" loading="lazy" data-falha="Imagem indisponível (' . $indisponivel . ')"></a>';
    }
    if ($tipo === 'audio') {
        return '<div class="crm-audio"><audio controls preload="metadata" src="' . e($url) . '" data-falha="Áudio indisponível (' . $indisponivel . ')"></audio>'
            . '<button type="button" class="crm-audio-velocidade" data-velocidade title="Velocidade do áudio">1×</button>'
            . '<a href="' . e($url . '&baixar=1') . '" class="crm-audio-baixar" title="Baixar o áudio"><i class="fa-solid fa-download" aria-hidden="true"></i><span class="sr-only">Baixar o áudio</span></a></div>';
    }
    if ($tipo === 'video') {
        return '<video controls preload="metadata" src="' . e($url) . '" data-falha="Vídeo indisponível (' . $indisponivel . ')"></video>';
    }

    $nome = trim((string) $mensagem['midia_nome']) !== '' ? $mensagem['midia_nome'] : 'Documento';

    return '<a href="' . e($url . '&baixar=1') . '" class="crm-midia-documento"><i class="fa-solid fa-file-arrow-down"></i> ' . e($nome) . '</a>';
}

/**
 * Botões do modelo como o cliente vê. Em mensagem simulada (modo de teste), viram botões que simulam
 * o toque do cliente, para testar a confirmação automática da reserva sem a Meta.
 */
function crmBotoesMensagem(array $mensagem): string
{
    $botoes = json_decode((string) ($mensagem['botoes'] ?? ''), true);
    if (!is_array($botoes) || $botoes === []) {
        return '';
    }

    $simular = $mensagem['status'] === 'simulada';
    $html = '<div class="crm-msg-botoes">';
    foreach ($botoes as $indice => $botao) {
        $texto = (string) ($botao['texto'] ?? '');
        $resposta = ($botao['tipo'] ?? '') === 'QUICK_REPLY';
        if ($simular && $resposta) {
            $html .= '<button type="button" class="crm-msg-botao crm-msg-botao--simular" data-simular-botao="' . (int) $mensagem['id'] . '" data-indice="' . (int) $indice . '" title="Modo de teste: simula o cliente tocando neste botão">'
                . '<i class="fa-solid fa-hand-pointer" aria-hidden="true"></i> ' . e($texto) . '</button>';
        } else {
            $icone = $resposta ? 'fa-reply' : (($botao['tipo'] ?? '') === 'URL' ? 'fa-arrow-up-right-from-square' : 'fa-phone');
            $html .= '<span class="crm-msg-botao"><i class="fa-solid ' . $icone . '" aria-hidden="true"></i> ' . e($texto) . '</span>';
        }
    }

    return $html . '</div>';
}

/**
 * Reações do cliente e da equipe embaixo do balão. A da equipe é um botão que tira a reação
 * (só nos canais em que a API deixa reagir).
 */
function crmReacoesMensagem(array $mensagem, bool $podeReagir): string
{
    $cliente = (string) ($mensagem['reacao_cliente'] ?? '');
    $equipe = (string) ($mensagem['reacao_equipe'] ?? '');
    if ($cliente === '' && $equipe === '') {
        return '';
    }

    $html = '<div class="crm-reacoes">';
    if ($cliente !== '') {
        $html .= '<span class="crm-reacao" title="Reação do contato">' . e($cliente) . '</span>';
    }
    if ($equipe !== '') {
        $html .= $podeReagir
            ? '<button type="button" class="crm-reacao crm-reacao--equipe" data-tirar-reacao="' . (int) $mensagem['id'] . '" title="Sua reação (clique para tirar)">' . e($equipe) . '</button>'
            : '<span class="crm-reacao crm-reacao--equipe" title="Reação da equipe">' . e($equipe) . '</span>';
    }

    return $html . '</div>';
}

/** Texto curto de uma mensagem para a citação ("Foto · legenda", "Áudio", o começo do texto). */
function crmPreviaCitacao(?string $tipo, ?string $corpo, ?string $midiaTipo): string
{
    if ($tipo === null) {
        return 'Mensagem apagada';
    }
    $previa = crmPreviaMensagem(['direcao' => 'entrada', 'tipo' => $tipo, 'corpo' => (string) $corpo, 'midia_tipo' => $midiaTipo]);

    return mb_strlen($previa, 'UTF-8') > 140 ? mb_substr($previa, 0, 139, 'UTF-8') . '…' : $previa;
}

/** Balão citado dentro da resposta (como no WhatsApp). Clicar leva até a mensagem original. */
function crmCitacaoMensagem(array $mensagem): string
{
    if (empty($mensagem['resposta_a_id'])) {
        return '';
    }
    $daEquipe = ($mensagem['cit_direcao'] ?? '') === 'saida';
    $quem = $daEquipe ? ($mensagem['cit_autor'] ? 'Você (' . $mensagem['cit_autor'] . ')' : 'Você') : 'Contato';

    return '<button type="button" class="crm-citacao' . ($daEquipe ? ' crm-citacao--equipe' : '') . '" data-ir-mensagem="' . (int) $mensagem['resposta_a_id'] . '" title="Ir para a mensagem citada">'
        . '<strong>' . e($quem) . '</strong><span>' . e(crmPreviaCitacao($mensagem['cit_tipo'] ?? null, $mensagem['cit_corpo'] ?? null, $mensagem['cit_midia_tipo'] ?? null)) . '</span></button>';
}

/**
 * O histórico da conversa (balões), do mais antigo para o mais novo. $canal liga o botão de reagir
 * (WhatsApp e Instagram; o Messenger não deixa a Página reagir pela API).
 */
function crmTelaMensagens(array $mensagens, string $canal = ''): string
{
    $podeReagir = crmCanalPermiteReacao($canal);

    if ($mensagens === []) {
        return '<p class="crm-vazio">Nenhuma mensagem nesta conversa.</p>';
    }

    $html = '';
    $diaAnterior = '';
    $hoje = crmHojeYmd();
    $ontem = crmAgoraDt()->modify('-1 day')->format('Y-m-d');
    foreach ($mensagens as $mensagem) {
        $dia = substr((string) $mensagem['criado_em'], 0, 10);
        if ($dia !== $diaAnterior) {
            $rotuloDia = $dia === $hoje ? 'Hoje' : ($dia === $ontem ? 'Ontem' : crmDataExtenso($dia));
            $html .= '<div class="crm-dia"><span>' . e($rotuloDia) . '</span></div>';
            $diaAnterior = $dia;
        }

        $hora = substr((string) $mensagem['criado_em'], 11, 5);

        if ($mensagem['tipo'] === 'sistema') {
            $alerta = str_starts_with((string) $mensagem['corpo'], 'ATENÇÃO');
            $html .= '<div class="crm-msg-sistema' . ($alerta ? ' crm-msg-sistema--alerta' : '') . '"><i class="fa-solid ' . ($alerta ? 'fa-triangle-exclamation' : 'fa-circle-info') . '"></i> '
                . e($mensagem['corpo']) . ' <span>' . e($hora) . '</span></div>';
            continue;
        }

        if ($mensagem['tipo'] === 'nota') {
            $html .= '<div class="crm-msg crm-msg--nota"><div class="crm-msg-rotulo"><i class="fa-solid fa-note-sticky"></i> Nota interna de ' . e($mensagem['autor_nome'] ?: '---') . ' (o cliente não vê)</div>'
                . '<div class="crm-msg-texto">' . crmTextoMensagem($mensagem['corpo']) . '</div><div class="crm-msg-rodape">' . e($hora) . '</div></div>';
            continue;
        }

        $saida = $mensagem['direcao'] === 'saida';
        $html .= '<div class="crm-msg ' . ($saida ? 'crm-msg--saida' : 'crm-msg--entrada') . ($mensagem['status'] === 'falhou' ? ' crm-msg--falhou' : '')
            . (!empty($mensagem['automatica']) ? ' crm-msg--automatica' : '')
            . ($mensagem['tipo'] === 'midia' && $mensagem['midia_tipo'] === 'sticker' ? ' crm-msg--figurinha' : '')
            . (!empty($mensagem['reacao_cliente']) || !empty($mensagem['reacao_equipe']) ? ' crm-msg--reagida' : '') . '" data-mensagem="' . (int) $mensagem['id'] . '">';

        $rotulos = [];
        if ($mensagem['tipo'] === 'template') {
            $rotulos[] = '<i class="fa-solid fa-file-lines"></i> Modelo "' . e($mensagem['template_nome']) . '"'
                . (isset(CRM_CATEGORIAS_TEMPLATE[$mensagem['template_categoria']]) ? ' · ' . e(CRM_CATEGORIAS_TEMPLATE[$mensagem['template_categoria']]) : '');
        }
        if ($mensagem['tipo'] === 'menu') {
            $rotulos[] = '<i class="fa-solid fa-list-ul"></i> Menu com botões';
        }
        if (!empty($mensagem['automatica'])) {
            $rotulos[] = '<i class="fa-solid fa-robot"></i> Automática';
        }
        if (!empty($mensagem['human_agent'])) {
            $rotulos[] = '<i class="fa-solid fa-user-clock"></i> Atendimento humano (depois das 24 h)';
        }
        if (!empty($mensagem['fora_do_sistema'])) {
            $rotulos[] = '<i class="fa-solid fa-arrow-up-right-from-square"></i> Enviada pela Meta, fora do CRM';
        }
        if ($saida && !empty($mensagem['autor_nome']) && empty($mensagem['automatica'])) {
            $rotulos[] = e($mensagem['autor_nome']);
        }
        if ($rotulos !== []) {
            $html .= '<div class="crm-msg-rotulo">' . implode(' · ', $rotulos) . '</div>';
        }
        $html .= crmCitacaoMensagem($mensagem);

        if ($mensagem['tipo'] === 'midia') {
            $html .= '<div class="crm-msg-midia">' . crmMidiaMensagem($mensagem) . '</div>';
        }
        if ($mensagem['tipo'] === 'nao_suportada') {
            $html .= '<div class="crm-msg-texto crm-msg-texto--aviso"><i class="fa-solid fa-circle-question"></i> Mensagem que o CRM ainda não mostra (' . e($mensagem['corpo']) . '). Veja no celular.</div>';
        } elseif (trim((string) $mensagem['corpo']) !== '') {
            $html .= '<div class="crm-msg-texto">' . crmTextoMensagem($mensagem['corpo']) . '</div>';
        }

        if (in_array($mensagem['tipo'], ['template', 'menu'], true)) {
            $html .= crmBotoesMensagem($mensagem);
        }

        if ($mensagem['status'] === 'falhou' && !empty($mensagem['erro'])) {
            $html .= '<div class="crm-msg-erro"><i class="fa-solid fa-triangle-exclamation"></i> ' . e($mensagem['erro']) . '</div>';
        }

        $html .= '<div class="crm-msg-rodape">' . e($hora) . ($saida ? ' ' . crmStatusMensagem($mensagem) : '') . '</div>';
        $html .= crmReacoesMensagem($mensagem, $podeReagir);
        // Botões ao lado do balão: responder citando (todos os canais) e reagir (WhatsApp e Instagram).
        if ($mensagem['status'] !== 'falhou') {
            $html .= '<div class="crm-msg-acoes">'
                . '<button type="button" class="crm-msg-acao crm-responder" data-responder="' . (int) $mensagem['id'] . '"'
                . ' data-quem="' . e($saida ? 'Você' : 'Contato') . '" data-previa="' . e(crmPreviaCitacao($mensagem['tipo'], $mensagem['corpo'], $mensagem['midia_tipo'])) . '"'
                . ' title="Responder citando esta mensagem" aria-label="Responder citando esta mensagem"><i class="fa-solid fa-reply" aria-hidden="true"></i></button>';
            if ($podeReagir && $mensagem['tipo'] !== 'nao_suportada') {
                $html .= '<button type="button" class="crm-msg-acao crm-reagir" data-reagir="' . (int) $mensagem['id'] . '" title="Reagir com emoji" aria-label="Reagir com emoji">'
                    . '<i class="fa-regular fa-face-smile" aria-hidden="true"></i></button>';
            }
            $html .= '</div>';
        }
        $html .= '</div>';
    }

    return $html;
}

/** Ícone de checagem para listas de situação (envios, automações). */
function crmSeloLigado(bool $ligado, string $sim = 'Ligado', string $nao = 'Desligado'): string
{
    return $ligado
        ? '<span class="crm-selo crm-selo--verde"><i class="fa-solid fa-circle-check" aria-hidden="true"></i> ' . e($sim) . '</span>'
        : '<span class="crm-selo crm-selo--cinza"><i class="fa-solid fa-circle-minus" aria-hidden="true"></i> ' . e($nao) . '</span>';
}

/** Navegação entre as telas do CRM (Início, Conversas, Envios, Relatórios, Ajustes do CRM). */
function crmTelaNavegacao(string $atual, int $aguardando = 0): string
{
    $itens = [
        'crm.php' => ['fa-comments', 'Conversas'],
        'crm-funil.php' => ['fa-filter-circle-dollar', 'Funil'],
        'crm-envios.php' => ['fa-paper-plane', 'Envios'],
        'crm-relatorios.php' => ['fa-chart-line', 'Relatórios'],
        'crm-configuracoes.php' => ['fa-sliders', 'Ajustes do CRM'],
    ];

    $html = '<nav class="crm-nav" aria-label="Telas do CRM">';
    foreach ($itens as $arquivo => [$icone, $rotulo]) {
        $ativo = $arquivo === $atual;
        $html .= '<a href="' . e($arquivo) . '" class="crm-nav-item' . ($ativo ? ' is-ativa' : '') . '"' . ($ativo ? ' aria-current="page"' : '') . ' title="' . e($rotulo) . '">'
            . '<i class="fa-solid ' . $icone . '" aria-hidden="true"></i> <span class="crm-nav-rotulo">' . e($rotulo) . '</span>'
            . ($arquivo === 'crm.php' ? ' <span class="crm-contador" data-contador-aguardando title="Esperando resposta"' . ($aguardando > 0 ? '' : ' hidden') . '>' . $aguardando . '</span>' : '')
            . '</a>';
    }

    return $html . '</nav>';
}
