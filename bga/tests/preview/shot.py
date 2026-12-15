import sys, subprocess, threading, http.server, functools
from playwright.sync_api import sync_playwright
import os
root = os.path.abspath(os.path.join(os.path.dirname(__file__), '..', '..'))
srv = http.server.ThreadingHTTPServer(('127.0.0.1', 8765), functools.partial(http.server.SimpleHTTPRequestHandler, directory=root))
threading.Thread(target=srv.serve_forever, daemon=True).start()
w = int(sys.argv[2]) if len(sys.argv) > 2 else 1100
with sync_playwright() as p:
    b = p.chromium.launch()
    pg = b.new_page(viewport={'width': w, 'height': 900})
    errs = []
    pg.on('console', lambda m: errs.append(m.text) if m.type == 'error' else None)
    pg.on('pageerror', lambda e: errs.append(str(e)))
    pg.goto('http://127.0.0.1:8765/tests/preview/index.html')
    pg.wait_for_timeout(800)
    pg.screenshot(path=sys.argv[1], full_page=True)
    sel = pg.query_selector('.tda-selectable')
    if sel:
        sel.click(); pg.wait_for_timeout(100); print('title after click:', pg.title())
    print('errors:', errs)
    b.close()
srv.shutdown()
