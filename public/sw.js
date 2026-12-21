// Service worker minimal : il rend l'application installable, rien de plus.
// Il ne met AUCUNE donnée en mémoire (ni pages, ni factures, ni PDF) :
// rien ne reste sur un appareil partagé, et l'application est toujours à jour.
// Seule exception : un message simple quand l'appareil n'a pas de connexion.
var HORS_LIGNE = '<!doctype html><html lang="fr"><head><meta charset="utf-8">' +
  '<meta name="viewport" content="width=device-width, initial-scale=1"><title>Hors connexion</title>' +
  '<style>body{font-family:system-ui,sans-serif;background:#f3f6fb;color:#2a2e50;display:flex;min-height:100vh;align-items:center;justify-content:center;margin:0;padding:24px;text-align:center}' +
  'h1{font-size:20px;margin:0 0 8px}p{margin:0 0 16px;color:#5f6473}button{background:#52aef7;color:#fff;border:0;border-radius:8px;padding:12px 20px;font-size:16px}</style></head>' +
  '<body><div><h1>Pas de connexion Internet</h1><p>Devis-Facture a besoin d\u2019Internet pour afficher vos données.</p>' +
  '<button onclick="location.reload()">Réessayer</button></div></body></html>';

self.addEventListener('install', function () { self.skipWaiting(); });
self.addEventListener('activate', function (event) { event.waitUntil(self.clients.claim()); });

self.addEventListener('fetch', function (event) {
  if (event.request.mode !== 'navigate') return;   // le reste passe directement par le réseau
  event.respondWith(fetch(event.request).catch(function () {
    return new Response(HORS_LIGNE, { status: 503, headers: { 'Content-Type': 'text/html; charset=utf-8' } });
  }));
});
