#!/usr/bin/env python3
"""Baut aus index.html + catalog.txt:
   dist/index.html  -> Artifact-Version (claude.ai)
   pwa/             -> installierbare Handy-App (PWA), offline-fähig
"""
import os, re, shutil, json, hashlib

ROOT = os.path.dirname(os.path.abspath(__file__))
src = open(os.path.join(ROOT, 'index.html'), encoding='utf-8').read()
cat = open(os.path.join(ROOT, 'catalog.txt'), encoding='utf-8').read()
base = src.replace('%%CATALOG%%', cat)

os.makedirs(os.path.join(ROOT, 'dist'), exist_ok=True)
open(os.path.join(ROOT, 'dist', 'index.html'), 'w', encoding='utf-8').write(base)

# ---------- PWA ----------
P = os.path.join(ROOT, 'pwa')
for sub in ('vendor', 'fonts/files', 'icons'):
    os.makedirs(os.path.join(P, sub), exist_ok=True)

NM = '/tmp/node_modules'
shutil.copy(f'{NM}/three/build/three.min.js', f'{P}/vendor/three.min.js')
shutil.copy(f'{NM}/jspdf/dist/jspdf.umd.min.js', f'{P}/vendor/jspdf.umd.min.js')

# Montserrat lokal (latin + latin-ext)
css_out = []
for w in (300, 400, 500, 600, 700):
    css = open(f'{NM}/@fontsource/montserrat/{w}.css', encoding='utf-8').read()
    for block in re.findall(r'/\*[^*]*\*/\s*@font-face\s*{[^}]*}', css):
        if re.search(r'/\*\s*montserrat-(latin|latin-ext)-\d+-normal\s*\*/', block):
            for f in re.findall(r'url\(\./files/([^)]+\.woff2)\)', block):
                shutil.copy(f'{NM}/@fontsource/montserrat/files/{f}', f'{P}/fonts/files/{f}')
            block = re.sub(r'url\(\./files/([^)]+\.woff)\)\s*format\(\'woff\'\)', '', block)
            block = re.sub(r',\s*;', ';', block)
            css_out.append(block)
open(f'{P}/fonts/fonts.css', 'w').write('\n'.join(css_out))

h = base
h = re.sub(r'<link rel="preconnect"[^>]*>\s*', '', h)
h = re.sub(r'<link href="https://fonts\.googleapis\.com[^>]*>', '<link rel="stylesheet" href="fonts/fonts.css">', h)
h = h.replace('https://cdnjs.cloudflare.com/ajax/libs/three.js/r128/three.min.js', 'vendor/three.min.js')
h = h.replace('https://cdnjs.cloudflare.com/ajax/libs/jspdf/2.5.1/jspdf.umd.min.js', 'vendor/jspdf.umd.min.js')
h = h.replace('<meta name="viewport" content="width=device-width,initial-scale=1">',
              '<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">\n'
              '<meta name="theme-color" content="#3d424a">\n'
              '<meta name="apple-mobile-web-app-capable" content="yes">\n'
              '<meta name="mobile-web-app-capable" content="yes">\n'
              '<meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">\n'
              '<meta name="apple-mobile-web-app-title" content="Beleuchtung">\n'
              '<link rel="manifest" href="manifest.webmanifest">\n'
              '<link rel="apple-touch-icon" href="icons/apple-touch-icon.png">\n'
              '<link rel="icon" type="image/png" sizes="32x32" href="icons/favicon-32.png">')
h = h.replace('<title>Peckal - Beleuchtungsrechner</title>', '<title>Peckal - Beleuchtungsrechner</title>')
sw_reg = ("<script>if('serviceWorker' in navigator&&(location.protocol==='https:'||location.hostname==='localhost'))"
          "addEventListener('load',()=>navigator.serviceWorker.register('sw.js').catch(()=>{}))</script>\n</body>")
h = h.replace('</body>', sw_reg)
open(f'{P}/index.html', 'w', encoding='utf-8').write(h)

manifest = {
    "name": "Peckal - Beleuchtungsrechner",
    "short_name": "Beleuchtung",
    "description": "Peckal - Beleuchtungsrechner: Lichtberechnung mit Flos-Leuchten nach EN 12464-1",
    "lang": "de-AT",
    "start_url": "./",
    "scope": "./",
    "display": "standalone",
    "orientation": "any",
    "background_color": "#3d424a",
    "theme_color": "#3d424a",
    "icons": [
        {"src": "icons/icon-192.png", "sizes": "192x192", "type": "image/png", "purpose": "any"},
        {"src": "icons/icon-512.png", "sizes": "512x512", "type": "image/png", "purpose": "any"},
        {"src": "icons/maskable-512.png", "sizes": "512x512", "type": "image/png", "purpose": "maskable"}
    ]
}
open(f'{P}/manifest.webmanifest', 'w').write(json.dumps(manifest, ensure_ascii=False, indent=2))

files = ['./', 'index.html', 'manifest.webmanifest', 'vendor/three.min.js', 'vendor/jspdf.umd.min.js', 'fonts/fonts.css'] + \
        ['fonts/files/' + f for f in sorted(os.listdir(f'{P}/fonts/files'))] + \
        ['icons/icon-192.png', 'icons/icon-512.png', 'icons/maskable-512.png', 'icons/apple-touch-icon.png', 'icons/favicon-32.png']
ver = hashlib.sha1(h.encode()).hexdigest()[:10]
sw = f"""const CACHE='beleuchtungsrechner-{ver}';
const FILES={json.dumps(files)};
self.addEventListener('install',e=>{{e.waitUntil(caches.open(CACHE).then(c=>c.addAll(FILES)).then(()=>self.skipWaiting()))}});
self.addEventListener('activate',e=>{{e.waitUntil(caches.keys().then(ks=>Promise.all(ks.filter(k=>k!==CACHE).map(k=>caches.delete(k)))).then(()=>self.clients.claim()))}});
self.addEventListener('fetch',e=>{{
  if(e.request.method!=='GET')return;
  const url=new URL(e.request.url);
  if(url.origin!==location.origin)return;
  if(e.request.mode==='navigate'){{
    e.respondWith(fetch(e.request).then(r=>{{const cp=r.clone();caches.open(CACHE).then(c=>c.put('index.html',cp));return r}}).catch(()=>caches.match('index.html')));return}}
  e.respondWith(caches.match(e.request).then(r=>r||fetch(e.request)));
}});
"""
open(f'{P}/sw.js', 'w').write(sw)
print('built', ver)

# ---------- WordPress-Einzeldatei ----------
import base64
icon = base64.b64encode(open(f'{P}/icons/apple-touch-icon.png', 'rb').read()).decode()
fav = base64.b64encode(open(f'{P}/icons/favicon-32.png', 'rb').read()).decode()
wp = base.replace('<meta name="viewport" content="width=device-width,initial-scale=1">',
    '<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">\n'
    '<meta name="theme-color" content="#3d424a">\n<meta name="apple-mobile-web-app-capable" content="yes">\n'
    '<meta name="mobile-web-app-capable" content="yes">\n<meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">\n'
    '<meta name="apple-mobile-web-app-title" content="Beleuchtung">\n<meta name="robots" content="noindex,nofollow">\n'
    f'<link rel="apple-touch-icon" href="data:image/png;base64,{icon}">\n<link rel="icon" type="image/png" href="data:image/png;base64,{fav}">'
).replace('<title>Peckal - Beleuchtungsrechner</title>', '<title>Peckal - Beleuchtungsrechner</title>')
open(os.path.join(ROOT, 'beleuchtungsrechner.html'), 'w', encoding='utf-8').write(wp)
print('wordpress file ok')
