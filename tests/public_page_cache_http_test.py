"""Real PHP HTTP regression: reusable HTML never reuses a visitor's identity or form token."""
import http.cookiejar
import json
import os
from pathlib import Path
import re
import shutil
import socket
import sqlite3
import subprocess
import tempfile
import time
import urllib.request

ROOT = Path(__file__).resolve().parents[1]
PHP = os.environ.get("PHP_BINARY", "php")

with tempfile.TemporaryDirectory(prefix="museum-public-cache-") as temporary:
    fixture = Path(temporary)
    public = fixture / "site" / "public"
    app = public / "app"
    app.mkdir(parents=True)
    shutil.copy(ROOT / "public/app/public_page_cache.php", app)
    module = app / 'public_page_cache.php'
    module.write_text(module.read_text().replace('catch(Throwable){', 'catch(Throwable $error){error_log($error->getMessage());'), encoding='utf-8')
    # Real helper and its definition-only dependencies, to exercise real contact nonces.
    for name in ["private_data.php", "microsite_contact.php", "microsite_data.php", "microsite_domains.php", "secondary_currency.php", "microsite_logo.php", "microsite_social.php", "microsite_images.php", "sample_website_provenance.php", "sample_benchmark.php", "signup_policy.php", "sample_media_provenance.php", "studio_time.php"]:
        shutil.copy(ROOT / "public/app" / name, app)
    database = fixture / "fixture.sqlite"
    connection = sqlite3.connect(database)
    tables = ["microsite_sites", "studio_settings", "artworks", "account_lifecycle", "studio_payment_preferences", "payment_connections", "payment_test_attempts", "studio_tax_profiles", "studio_tax_registrations"]
    for table in tables:
        connection.execute(f"CREATE TABLE {table}(studio_id INTEGER,id INTEGER,value TEXT)")
    connection.executescript("""
      CREATE TABLE studios(id INTEGER,owner_user_id INTEGER,status TEXT,account_kind TEXT,name TEXT);
      CREATE TABLE users(id INTEGER,display_name TEXT,status TEXT);
      CREATE TABLE artwork_images(id INTEGER,artwork_id INTEGER,storage_path TEXT,is_public INTEGER);
      CREATE TABLE account_emergency_controls(account_id TEXT,website_forced_offline INTEGER);
      ALTER TABLE account_lifecycle ADD COLUMN account_id TEXT;
      INSERT INTO studios VALUES(1,1,'active','artist','Artist');
      INSERT INTO users VALUES(1,'Artist','active');
      INSERT INTO artworks VALUES(1,10,'price 100');
      INSERT INTO account_lifecycle VALUES(1,1,'active','account1');
    """)
    connection.commit()
    (public / "index.php").write_text("""<?php
    define('STUDIO_OPS',true); session_start();
    function installed(){return true;}
    function config($key,$default=null){return $default;}
    function db(){static $pdo;return $pdo??=new PDO('sqlite:'.dirname(__DIR__,2).'/fixture.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);}
    function csrf_token(){return $_SESSION['csrf_token']??=bin2hex(random_bytes(32));}
    function csp_nonce(){return $GLOBALS['nonce'];}
    $GLOBALS['nonce']=bin2hex(random_bytes(18));
    if(isset($_SERVER['HTTP_X_FIXTURE_SIGNED_IN']))$_SESSION['user_id']=22;
    if(isset($_SERVER['HTTP_X_FIXTURE_PERSONAL_FLASH']))$_SESSION['flash']='personal';
    require __DIR__.'/app/public_page_cache.php';
    public_page_cache_boot();
    public_page_cache_capture(1);
    require __DIR__.'/app/microsite_contact.php';
    $form=microsite_contact_form_state($_SESSION,1,csrf_token(),time());
    http_response_code(200);header('Content-Type: text/html');
    echo '<html><p>'.db()->query('SELECT value FROM artworks WHERE id=10')->fetchColumn().'</p><p>render:'.bin2hex(random_bytes(12)).'</p><script nonce="'.csp_nonce().'"></script><form><input name="csrf_token" value="'.csrf_token().'"><input name="contact_token" value="'.$form['token'].'"></form></html>';
    """, encoding="utf-8")
    with socket.socket() as sock:
        sock.bind(("127.0.0.1", 0))
        port = sock.getsockname()[1]
    log = (fixture / "server.log").open("w+")
    server = subprocess.Popen([PHP, "-S", f"127.0.0.1:{port}", "-t", str(public)], stdout=log, stderr=log)
    try:
        for attempt in range(50):
            try:
                with socket.create_connection(("127.0.0.1", port), timeout=.1):
                    break
            except OSError:
                time.sleep(.1)
        def visit(query="", headers=None):
            request = urllib.request.Request(f"http://127.0.0.1:{port}/" + (query or "?page=microsite-public&site=artist"), headers={"Host": "studio.example.test", **(headers or {})})
            with urllib.request.urlopen(request) as response:
                return dict(response.headers), response.read().decode()
        first_headers, first = visit()
        second_headers, second = visit()
        assert first_headers.get("X-Museum-Page-Cache") == "MISS"
        assert second_headers.get("X-Museum-Page-Cache") == "HIT", (second_headers, (fixture/'server.log').read_text())
        def value(body, name):
            return re.search('name="' + name + '" value="([^"]+)"', body).group(1)
        assert re.search(r"render:([a-f0-9]+)", first)[1] == re.search(r"render:([a-f0-9]+)", second)[1]
        assert value(first, "csrf_token") != value(second, "csrf_token")
        assert value(first, "contact_token") != value(second, "contact_token")
        assert re.search('nonce="([^"]+)"', first)[1] != re.search('nonce="([^"]+)"', second)[1]
        copies = list((fixture / "site" / "museum-studio-data" / "public-page-cache").glob("*.json"))
        assert len(copies) == 1
        saved = copies[0].read_text()
        assert value(first, "csrf_token") not in saved and value(first, "contact_token") not in saved
        connection.execute("UPDATE artworks SET value='price 250' WHERE id=10")
        connection.commit()
        changed_headers, changed = visit()
        assert changed_headers.get("X-Museum-Page-Cache") == "MISS" and "price 250" in changed
        assert visit()[0].get("X-Museum-Page-Cache") == "HIT"
        for query in ["?page=public-lookbook&token=private", "?site_preview=private", "?preview=1", "?page=login"]:
            assert "X-Museum-Page-Cache" not in visit(query)[0]
        assert "X-Museum-Page-Cache" not in visit(headers={"X-Fixture-Signed-In": "1"})[0]
        assert "X-Museum-Page-Cache" not in visit(headers={"X-Fixture-Personal-Flash": "1"})[0]
        connection.execute("INSERT INTO account_emergency_controls VALUES('account1',1)")
        connection.commit()
        assert visit()[0].get("X-Museum-Page-Cache") == "MISS"
        print("PASS: real HTTP MISS/HIT, fresh CSP/CSRF/contact tokens, private-session bypass, immediate price and emergency invalidation")
    finally:
        server.terminate()
        server.wait(timeout=10)
        connection.close()
        log.close()
