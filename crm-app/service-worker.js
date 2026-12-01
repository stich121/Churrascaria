/*
 * Service Worker do APP DO CRM (PWA separado do site de reservas).
 *
 * Estratégia pensada para um sistema com login por sessão e dados que mudam
 * o tempo todo (reservas):
 *  - Páginas .php e navegações: SEMPRE rede primeiro (nunca servir reserva
 *    desatualizada nem página de outro usuário a partir do cache). Sem rede,
 *    cai numa página offline amigável.
 *  - Arquivos estáticos (css, js, imagens, fontes): cache primeiro, com
 *    atualização em segundo plano. Deixa o app abrir rápido.
 *
 * A versão vem do endereço de registro (service-worker.js?v=CRM_APP_VERSAO, ver
 * pwa-head.php e versao.php): subir a versão do app renova o cache dos aparelhos instalados.
 */
const VERSION = 'crm-app-' + (new URL(self.location.href).searchParams.get('v') || '1');
const STATIC_CACHE = `${VERSION}-estatico`;
const OFFLINE_URL = 'offline.html';

const PRECACHE = [
  OFFLINE_URL,
  'manifest.json',
  'icons/icon-192.png',
  'icons/icon-512.png',
  'icons/apple-touch-icon.png',
];

self.addEventListener('install', (event) => {
  event.waitUntil(
    caches.open(STATIC_CACHE).then((cache) => cache.addAll(PRECACHE)).then(() => self.skipWaiting())
  );
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys().then((keys) =>
      Promise.all(keys.filter((k) => !k.startsWith(VERSION)).map((k) => caches.delete(k)))
    ).then(() => self.clients.claim())
  );
});

function ehEstatico(url) {
  return /\.(css|js|png|jpe?g|gif|svg|webp|ico|woff2?|ttf|eot)(\?.*)?$/i.test(url);
}

self.addEventListener('fetch', (event) => {
  const req = event.request;

  // Só lidamos com GET. POST (login, salvar reserva, etc.) sempre vai à rede.
  if (req.method !== 'GET') return;

  const url = new URL(req.url);

  // Navegações e páginas dinâmicas (.php): rede primeiro, offline como reserva.
  const ehNavegacao = req.mode === 'navigate';
  const ehPhp = url.origin === self.location.origin && url.pathname.endsWith('.php');
  if (ehNavegacao || ehPhp) {
    event.respondWith(
      fetch(req).catch(() => {
        if (ehNavegacao) return caches.match(OFFLINE_URL);
        return new Response('', { status: 503, statusText: 'Offline' });
      })
    );
    return;
  }

  // Estáticos (mesmo domínio ou Font Awesome do CDN): cache primeiro.
  if (ehEstatico(url.href)) {
    event.respondWith(
      caches.match(req).then((cacheado) => {
        const naRede = fetch(req)
          .then((resp) => {
            if (resp && (resp.ok || resp.type === 'opaque')) {
              const copia = resp.clone();
              caches.open(STATIC_CACHE).then((cache) => cache.put(req, copia));
            }
            return resp;
          })
          .catch(() => cacheado);
        return cacheado || naRede;
      })
    );
  }
});

// ── Avisos com o app/aba fechado (Web Push; quem manda é o lib/CrmPush.php) ──
// O conteúdo chega cifrado e o navegador decifra antes de entregar aqui: { titulo, corpo, url, tag, tipo }.
self.addEventListener('push', (event) => {
  let dados = {};
  try {
    dados = event.data ? event.data.json() : {};
  } catch (e) {
    dados = {};
  }

  event.waitUntil(
    self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((janelas) => {
      // CRM aberto e em foco: a própria tela já avisa a mensagem nova (som e aviso na tela).
      const crmEmFoco = janelas.some((j) => j.focused && new URL(j.url).pathname.endsWith('/crm.php'));
      if (crmEmFoco && dados.tipo === 'mensagem') return undefined;

      return self.registration.showNotification(dados.titulo || 'Nova mensagem no CRM', {
        body: dados.corpo || '',
        tag: dados.tag || 'crm',
        renotify: true,
        icon: 'icons/icon-192.png',
        badge: 'icons/icon-192.png',
        lang: 'pt-BR',
        data: { url: dados.url || 'crm.php' },
      });
    })
  );
});

// Tocar no aviso abre a conversa (reaproveita uma janela do sistema já aberta).
self.addEventListener('notificationclick', (event) => {
  event.notification.close();
  const destino = new URL((event.notification.data && event.notification.data.url) || 'crm.php', self.registration.scope);
  if (destino.origin !== self.location.origin) return;

  event.waitUntil(
    self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((janelas) => {
      const aberta = janelas.find((j) => new URL(j.url).origin === destino.origin && 'navigate' in j);
      if (aberta) {
        return aberta.navigate(destino.href).then((j) => (j || aberta).focus()).catch(() => self.clients.openWindow(destino.href));
      }
      return self.clients.openWindow(destino.href);
    })
  );
});
