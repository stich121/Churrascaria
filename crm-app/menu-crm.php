<?php
// Barra de cima do app do CRM (no lugar do menu do site). Inclua depois de exigirDesenvolvedor()/exigirNivel():
// include __DIR__ . '/menu-crm.php';
// Tem a casa escolhida (vale no painel do dia, Envios, Funil e Relatórios), o atalho para o site de reservas
// (se $SITE_URL estiver no config.php), o botão de instalar o app e o menu do usuário.

if (!function_exists('nivelFuncionario')) {
    http_response_code(404);
    exit;
}

$churrascariaMenu = churrascariaSelecionada();
$opcoesChurrascariaMenu = opcoesChurrascariaNavegacao();
$nomeChurrascariaMenu = $churrascariaMenu === 'casarao-itau' ? 'Casarão Itau' : CHURRASCARIA_PADRAO;
$rotulosCurtosMenu = ['pampulha' => 'Pampulha', 'casarao-itau' => 'Casarão Itaú', 'todas' => 'Todos'];

$primeiroNomeMenu = trim((string) ($_SESSION['funcionario_nome'] ?? ''));
$primeiroNomeMenu = $primeiroNomeMenu !== '' ? explode(' ', $primeiroNomeMenu)[0] : 'Minha conta';

$urlSiteMenu = function_exists('crmUrlSite') ? crmUrlSite('dashboard.php') : null;
$urlTrocarSenhaMenu = function_exists('crmUrlSite') ? crmUrlSite('trocar-senha.php') : null;
?>
    <nav class="navbar navbar-funcionario navbar-crm-app<?= $churrascariaMenu === 'casarao-itau' ? ' navbar--casarao' : '' ?>">
        <div class="container">
            <div class="navbar-content">
                <div class="logo">
                    <a href="crm.php" title="Ir para as conversas">
                        <img src="<?= e(logoChurrascaria($nomeChurrascariaMenu)) ?>" alt="<?= e($nomeChurrascariaMenu) ?>" class="logo-img">
                    </a>
                    <span class="crm-app-marca">CRM</span>
                </div>
                <div class="menu-unidade" role="group" aria-label="Churrascaria">
                    <?php foreach ($opcoesChurrascariaMenu as $chaveMenu => $rotuloMenu): ?>
                        <a href="<?= e(urlTrocarChurrascaria($chaveMenu)) ?>"
                           class="menu-unidade-opcao<?= $churrascariaMenu === $chaveMenu ? ' is-active' : '' ?>"
                           <?= $churrascariaMenu === $chaveMenu ? 'aria-current="true"' : '' ?>><?= e($rotulosCurtosMenu[$chaveMenu] ?? $rotuloMenu) ?></a>
                    <?php endforeach; ?>
                </div>
                <button class="nav-hamburger" aria-label="Menu" aria-expanded="false"><span></span><span></span><span></span></button>
                <ul class="funcionario-nav-links">
                    <li class="menu-item-instalar" data-crm-instalar hidden><a href="#" role="button"><i class="fa-solid fa-download menu-icone"></i>Instalar app</a></li>
                    <?php if ($urlSiteMenu !== null): ?>
                        <li><a href="<?= e($urlSiteMenu) ?>" target="_blank" rel="noopener" title="Abre o sistema de reservas em outra janela"><i class="fa-solid fa-calendar-check menu-icone"></i>Reservas <i class="fa-solid fa-arrow-up-right-from-square menu-externo" aria-hidden="true"></i></a></li>
                    <?php endif; ?>
                    <li class="menu-grupo menu-grupo--usuario">
                        <button type="button" class="menu-grupo-botao" aria-expanded="false" aria-controls="menu-usuario">
                            <i class="fa-solid fa-circle-user menu-icone"></i><?= e($primeiroNomeMenu) ?> <i class="fa-solid fa-chevron-down menu-grupo-seta"></i>
                        </button>
                        <ul class="menu-submenu" id="menu-usuario">
                            <?php if ($urlTrocarSenhaMenu !== null): ?>
                                <li><a href="<?= e($urlTrocarSenhaMenu) ?>" target="_blank" rel="noopener"><i class="fa-solid fa-key menu-icone"></i>Trocar senha</a></li>
                            <?php endif; ?>
                            <li><span class="menu-versao"><i class="fa-solid fa-circle-info menu-icone"></i>App do CRM <?= e(CRM_APP_VERSAO) ?></span></li>
                            <li><a href="logout.php" class="menu-sair"><i class="fa-solid fa-right-from-bracket menu-icone"></i>Sair</a></li>
                        </ul>
                    </li>
                </ul>
            </div>
        </div>
    </nav>
