<?php

declare(strict_types=1);

/**
 * SQLite veritabanı. Tek dosya; yedeklemesi ve taşınması kolay.
 * Şema sürümlüdür: yeni sürümde eklenen adımlar ilk bağlantıda kendiliğinden uygulanır.
 */
function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    $file = DATA_DIR . '/zenith.sqlite';
    $pdo = new PDO('sqlite:' . $file, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    // Veritabanı yalnızca hesap sahibine açık (WAL/SHM dosyaları aynı izni alır).
    if (is_file($file) && (fileperms($file) & 0077)) {
        @chmod($file, 0600);
    }
    $pdo->exec('PRAGMA busy_timeout = 8000');
    $pdo->exec('PRAGMA journal_mode = WAL');
    $pdo->exec('PRAGMA synchronous = NORMAL');
    $pdo->exec('PRAGMA foreign_keys = ON');
    db_migrate($pdo);
    return $pdo;
}

function q(string $sql, array $params = []): PDOStatement
{
    $st = db()->prepare($sql);
    $st->execute($params);
    return $st;
}

function q_one(string $sql, array $params = []): ?array
{
    $row = q($sql, $params)->fetch();
    return $row === false ? null : $row;
}

function q_all(string $sql, array $params = []): array
{
    return q($sql, $params)->fetchAll();
}

function q_val(string $sql, array $params = []): mixed
{
    $v = q($sql, $params)->fetchColumn();
    return $v === false ? null : $v;
}

/** Yazma işlemi: iç içe çağrılarda dıştaki işlem kullanılır. */
function tx(callable $fn): mixed
{
    $pdo = db();
    if ($pdo->inTransaction()) {
        return $fn();
    }
    $pdo->exec('BEGIN IMMEDIATE');
    try {
        $result = $fn();
        $pdo->exec('COMMIT');
        return $result;
    } catch (Throwable $e) {
        $pdo->exec('ROLLBACK');
        throw $e;
    }
}

function meta_get(string $key): ?string
{
    $v = q_val('SELECT value FROM meta WHERE key = ?', [$key]);
    return $v === null ? null : (string) $v;
}

function meta_set(string $key, string $value): void
{
    q('INSERT INTO meta (key, value) VALUES (?, ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value', [$key, $value]);
}

function db_migrate(PDO $pdo): void
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS meta (key TEXT PRIMARY KEY, value TEXT NOT NULL)');
    $version = (int) ($pdo->query("SELECT value FROM meta WHERE key = 'schema_version'")->fetchColumn() ?: 0);
    $steps = db_schema_steps();
    if ($version >= count($steps)) {
        return;
    }
    $pdo->exec('BEGIN IMMEDIATE');
    try {
        // Başka bir istek aynı anda yükseltmiş olabilir
        $version = (int) ($pdo->query("SELECT value FROM meta WHERE key = 'schema_version'")->fetchColumn() ?: 0);
        for ($i = $version; $i < count($steps); $i++) {
            foreach ($steps[$i] as $step) {
                is_string($step) ? $pdo->exec($step) : $step($pdo);
            }
        }
        $st = $pdo->prepare("INSERT INTO meta (key, value) VALUES ('schema_version', ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value");
        $st->execute([(string) count($steps)]);
        $pdo->exec('COMMIT');
    } catch (Throwable $e) {
        $pdo->exec('ROLLBACK');
        throw $e;
    }
}

/** Şema adımları (SQL ya da function (PDO $pdo)). Yalnızca SONA ekleyin; mevcut adımları değiştirmeyin. */
function db_schema_steps(): array
{
    return [
        [
            'CREATE TABLE settings (key TEXT PRIMARY KEY, value TEXT NOT NULL)',
            "CREATE TABLE media (
                id INTEGER PRIMARY KEY,
                file TEXT NOT NULL UNIQUE,
                alt TEXT NOT NULL DEFAULT '',
                width INTEGER NOT NULL DEFAULT 0,
                height INTEGER NOT NULL DEFAULT 0,
                mime TEXT NOT NULL DEFAULT '',
                variants TEXT NOT NULL DEFAULT '[]',
                created_at TEXT NOT NULL
            )",
            "CREATE TABLE categories (
                id INTEGER PRIMARY KEY,
                slug TEXT NOT NULL UNIQUE,
                title TEXT NOT NULL,
                description TEXT NOT NULL DEFAULT '',
                sort_order INTEGER NOT NULL DEFAULT 100,
                updated_at TEXT NOT NULL
            )",
            "CREATE TABLE products (
                id INTEGER PRIMARY KEY,
                slug TEXT NOT NULL UNIQUE,
                title TEXT NOT NULL,
                data TEXT NOT NULL DEFAULT '{}',
                price_usd REAL NOT NULL DEFAULT 0,
                compare_at_usd REAL,
                stock_status TEXT NOT NULL DEFAULT 'in_stock',
                stock_quantity INTEGER,
                published INTEGER NOT NULL DEFAULT 1,
                featured INTEGER NOT NULL DEFAULT 0,
                category_id INTEGER REFERENCES categories(id) ON DELETE SET NULL,
                sort_order INTEGER NOT NULL DEFAULT 100,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL
            )",
            "CREATE TABLE posts (
                id INTEGER PRIMARY KEY,
                slug TEXT NOT NULL UNIQUE,
                title TEXT NOT NULL,
                data TEXT NOT NULL DEFAULT '{}',
                published INTEGER NOT NULL DEFAULT 1,
                published_at TEXT NOT NULL,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL
            )",
            "CREATE TABLE pages (
                id INTEGER PRIMARY KEY,
                slug TEXT NOT NULL UNIQUE,
                title TEXT NOT NULL,
                data TEXT NOT NULL DEFAULT '{}',
                published INTEGER NOT NULL DEFAULT 1,
                show_in_footer INTEGER NOT NULL DEFAULT 1,
                sort_order INTEGER NOT NULL DEFAULT 100,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL
            )",
            "CREATE TABLE orders (
                id INTEGER PRIMARY KEY,
                order_number INTEGER NOT NULL UNIQUE,
                access_key TEXT NOT NULL,
                status TEXT NOT NULL,
                payment_method TEXT NOT NULL,
                total_try REAL NOT NULL,
                subtotal_usd REAL NOT NULL DEFAULT 0,
                exchange_rate REAL NOT NULL DEFAULT 0,
                shipping_try REAL NOT NULL DEFAULT 0,
                first_name TEXT NOT NULL,
                last_name TEXT NOT NULL,
                email TEXT NOT NULL,
                phone TEXT NOT NULL,
                shipping_address TEXT NOT NULL DEFAULT '{}',
                invoice TEXT NOT NULL DEFAULT '{}',
                customer_note TEXT NOT NULL DEFAULT '',
                admin_note TEXT NOT NULL DEFAULT '',
                carrier TEXT NOT NULL DEFAULT '',
                tracking_number TEXT NOT NULL DEFAULT '',
                tracking_url TEXT NOT NULL DEFAULT '',
                paytr TEXT NOT NULL DEFAULT '{}',
                consent TEXT NOT NULL DEFAULT '{}',
                source TEXT NOT NULL DEFAULT 'web',
                paid_at TEXT,
                shipped_at TEXT,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL
            )",
            'CREATE INDEX orders_status ON orders(status)',
            'CREATE INDEX orders_email ON orders(email)',
            "CREATE TABLE order_items (
                id INTEGER PRIMARY KEY,
                order_id INTEGER NOT NULL REFERENCES orders(id) ON DELETE CASCADE,
                product_id INTEGER,
                title TEXT NOT NULL,
                quantity INTEGER NOT NULL,
                unit_price_usd REAL NOT NULL DEFAULT 0,
                unit_price_try REAL NOT NULL DEFAULT 0,
                line_total_try REAL NOT NULL DEFAULT 0
            )",
            'CREATE INDEX order_items_order ON order_items(order_id)',
            "CREATE TABLE order_events (
                id INTEGER PRIMARY KEY,
                order_id INTEGER NOT NULL REFERENCES orders(id) ON DELETE CASCADE,
                type TEXT NOT NULL,
                message TEXT NOT NULL,
                created_at TEXT NOT NULL
            )",
            'CREATE INDEX order_events_order ON order_events(order_id)',
            "CREATE TABLE contact_messages (
                id INTEGER PRIMARY KEY,
                name TEXT NOT NULL,
                phone TEXT NOT NULL DEFAULT '',
                email TEXT NOT NULL DEFAULT '',
                subject TEXT NOT NULL DEFAULT '',
                product TEXT NOT NULL DEFAULT '',
                message TEXT NOT NULL,
                status TEXT NOT NULL DEFAULT 'new',
                ip TEXT NOT NULL DEFAULT '',
                created_at TEXT NOT NULL
            )",
            "CREATE TABLE users (
                id INTEGER PRIMARY KEY,
                email TEXT NOT NULL UNIQUE,
                name TEXT NOT NULL,
                password_hash TEXT NOT NULL,
                created_at TEXT NOT NULL,
                last_login_at TEXT
            )",
            'CREATE TABLE rate_limits (key TEXT PRIMARY KEY, window_start INTEGER NOT NULL, count INTEGER NOT NULL)',
            "CREATE TABLE mail_log (
                id INTEGER PRIMARY KEY,
                recipients TEXT NOT NULL,
                subject TEXT NOT NULL,
                status TEXT NOT NULL,
                error TEXT NOT NULL DEFAULT '',
                created_at TEXT NOT NULL
            )",
        ],
        // 2: firma adresi vergi levhasına göre "No: 16 A"; vergi dairesi/no; yasal sayfalardaki sabit adres {{ADRES}} olur
        [static function (PDO $pdo): void {
            db_firma_bilgisi_2026_11($pdo);
        }],
        // 3: liste fiyatları %50 artırıldı (Z5 1725, Z7 Lite 2550, Z7 Pro 3150 USD) ve metinlerdeki USD fiyatlar
        [static function (PDO $pdo): void {
            db_fiyat_artisi_2026_11($pdo);
        }],
        // 4: ana sayfa başlığı/açıklaması Google sınırına sığsın (60 / 160 karakter); panelde değiştirilmişse dokunmaz
        [static function (PDO $pdo): void {
            $raw = $pdo->query("SELECT value FROM settings WHERE key = 'site'")->fetchColumn();
            $s = $raw ? (json_decode((string) $raw, true) ?: []) : [];
            if (!$s) {
                return;
            }
            $once = $s;
            if (($s['defaultTitle'] ?? '') === 'Zenith Türkiye | Zenith Z5, Z7 Lite ve Z7 Pro Arıza Tespit Cihazları') {
                $s['defaultTitle'] = 'Zenith Türkiye: Z5, Z7 Lite ve Z7 Pro Arıza Tespit Cihazları';
            }
            if (($s['defaultDescription'] ?? '') === 'Zenith Z5, Z7 Lite ve Z7 Pro çok markalı arıza tespit cihazları: topoloji taraması, J2534, CAN-FD/DoIP, 24V ve EV batarya analizi. 2 yıl garanti, ücretsiz kargo.') {
                $s['defaultDescription'] = 'Zenith Z5, Z7 Lite ve Z7 Pro çok markalı arıza tespit cihazları: topoloji taraması, J2534, CAN-FD/DoIP, 24V ve EV batarya analizi. 2 yıl garanti.';
            }
            if ($s === $once) {
                return;
            }
            $pdo->prepare("INSERT INTO settings (key, value) VALUES ('site', ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value")->execute([json_encode($s, JSON_UNESCAPED_UNICODE)]);
            $v = (int) ($pdo->query("SELECT value FROM meta WHERE key = 'content_version'")->fetchColumn() ?: 0) + 1;
            $m = $pdo->prepare('INSERT INTO meta (key, value) VALUES (?, ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value');
            $m->execute(['content_version', (string) $v]);
            $m->execute(['content_updated_at', gmdate('Y-m-d\\TH:i:s\\Z')]);
        }],
        // 5: FCA SGW rehberi — "2018+ çoğu araç" ABD'ye özgü; Stellantis'in bölge yolları ve Türkiye notu (panelde değiştirilmişse dokunmaz)
        [static function (PDO $pdo): void {
            db_fca_sgw_rehberi_2026_12($pdo);
        }],
        // Yeni adımlar buraya, sona eklenir (ör. içerik paketi: db_icerik_uygula($pdo, __DIR__ . '/../icerik/<klasör>')).
    ];
}

/**
 * Fiyat artışı (2026-11-21, %50): USD liste fiyatı hâlâ eski değerdeyse yenisi yazılır ve o ürünün metinlerindeki
 * (ör. SSS) "x ABD doları" ifadesi güncellenir; karşılaştırma rehberindeki fiyat tablosu ve satırı da değişir.
 * Panelde elle değiştirilmiş fiyatlara dokunmaz. Kur marjı (markupPercent) 0 kalır: artış kura değil fiyata uygulanır,
 * böylece sitede gösterilen TCMB kuru doğru kalır. Yalnızca PDO kullanır.
 */
function db_fiyat_artisi_2026_11(PDO $pdo): void
{
    if ((int) $pdo->query('SELECT COUNT(*) FROM products')->fetchColumn() === 0) {
        return;
    }
    $fiyatlar = [
        'zenith-z5' => [1150, 1725, '1.150 ABD', '1.725 ABD'],
        'zenith-z7-lite' => [1700, 2550, '1.700 ABD', '2.550 ABD'],
        'zenith-z7-pro' => [2100, 3150, '2.100 ABD', '3.150 ABD'],
    ];
    $now = gmdate('Y-m-d\\TH:i:s\\Z');
    $degisti = false;
    $sec = $pdo->prepare('SELECT id, price_usd, data FROM products WHERE slug = ?');
    $up = $pdo->prepare('UPDATE products SET price_usd = ?, data = ?, updated_at = ? WHERE id = ?');
    foreach ($fiyatlar as $slug => [$eski, $yeni, $eskiMetin, $yeniMetin]) {
        $sec->execute([$slug]);
        $row = $sec->fetch(PDO::FETCH_ASSOC);
        if (!$row || abs((float) $row['price_usd'] - $eski) > 0.001) {
            continue;
        }
        $up->execute([$yeni, str_replace($eskiMetin, $yeniMetin, (string) $row['data']), $now, (int) $row['id']]);
        $degisti = true;
    }

    $sec = $pdo->prepare('SELECT id, data FROM posts WHERE slug = ?');
    $sec->execute(['zenith-z5-z7-lite-z7-pro-karsilastirma']);
    $row = $sec->fetch(PDO::FETCH_ASSOC);
    if ($row) {
        // JSON içinde "/" kaçışlı saklanabilir: metin çözülüp değiştirilir
        $data = json_decode((string) $row['data'], true) ?: [];
        $html = (string) ($data['contentHtml'] ?? '');
        $yeni = str_replace(
            ['<td>1.150 USD</td><td>1.700 USD</td><td>2.100 USD</td>', '1.150 / 1.700 / 2.100 USD'],
            ['<td>1.725 USD</td><td>2.550 USD</td><td>3.150 USD</td>', '1.725 / 2.550 / 3.150 USD'],
            $html,
        );
        if ($yeni !== $html) {
            $data['contentHtml'] = $yeni;
            $pdo->prepare('UPDATE posts SET data = ?, updated_at = ? WHERE id = ?')->execute([json_encode($data, JSON_UNESCAPED_UNICODE), $now, (int) $row['id']]);
            $degisti = true;
        }
    }

    if ($degisti) {
        $v = (int) ($pdo->query("SELECT value FROM meta WHERE key = 'content_version'")->fetchColumn() ?: 0) + 1;
        $m = $pdo->prepare('INSERT INTO meta (key, value) VALUES (?, ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value');
        $m->execute(['content_version', (string) $v]);
        $m->execute(['content_updated_at', $now]);
    }
}

/**
 * FCA SGW rehberi (2026-12-07): "2018 ve sonrası FCA araçlarının çoğu" ifadesi ABD pazarına aittir; Stellantis'in
 * Avrupa portalı geçidi yalnızca bağlantı özellikli bazı araçlarda sayar ve AutoAuth'u yalnızca Kuzey Amerika için
 * listeler (Türkiye Avrupa listesinde yok). Her değişiklik yalnızca eski metin aynen duruyorsa yapılır; panelde
 * yeniden yazılmış metne dokunulmaz. Yalnızca PDO kullanır.
 */
function db_fca_sgw_rehberi_2026_12(PDO $pdo): void
{
    $sec = $pdo->prepare('SELECT id, data FROM posts WHERE slug = ?');
    $sec->execute(['fca-sgw-kilidi-autoauth']);
    $row = $sec->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return;
    }
    $data = json_decode((string) $row['data'], true) ?: [];
    $once = $data;
    $degistir = static function (string $metin, array $ciftler): string {
        foreach ($ciftler as [$eski, $yeni]) {
            $metin = str_replace($eski, $yeni, $metin);
        }
        return $metin;
    };

    $data['contentHtml'] = $degistir((string) ($data['contentHtml'] ?? ''), [
        [
            '<p>FCA, SGW’yi 2018 ve sonrası model yılı araçlarının çoğuna yerleştirdiğini belirtmiştir. Sektör kaynakları',
            '<p>ABD pazarında FCA, SGW’yi 2018 ve sonrası model yılı araçlarının çoğuna yerleştirdiğini belirtmiştir. Stellantis’in Avrupa teknik bilgi portalı ise geçidi “bağlantı özellikli bazı FCA araçlarında” bulunan bir modül olarak tanımlar. Sektör kaynakları',
        ],
        [
            'Bu yazı FCA ve AutoAuth üzerine odaklanır.</p>',
            'Markalara göre erişim yollarının özeti <a href="/sozluk/sgw-guvenlik-gecidi">SGW (güvenlik geçidi)</a> sözlük maddesinde; bu yazı FCA ve AutoAuth üzerine odaklanır.</p>',
        ],
        [
            '<p>AutoAuth’un yardım sayfaları ABD ve Kanada odaklıdır; Avrupa pazarına özgü bir akış tanımlanmaz. Türkiye’de satılan AB menşeli FCA araçlarında (örneğin Fiat Egea) AutoAuth akışı tarafımızca test edilmedi. Avrupa spesifikasyonlu araçlarda ağ geçidine erişim yöntemi farklı olabilir.</p>',
            '<p>Stellantis, AutoAuth’u yalnızca Kuzey Amerika (ABD, Kanada, Meksika) için erişim yolu olarak listeler. AB ülkelerinde kod silme ve aktif test gibi geçici yazma işlemleri, teşhis cihazlarının içine yerleştirilen kütüphanelerle yapılır; diğer ülkelerde erişim yalnızca Stellantis’in onay listesindeki cihazlarla mümkündür. Türkiye, Stellantis’in Avrupa listesinde yer almaz.</p><p>Türkiye’de satılan FCA araçlarında (örneğin Fiat Egea) geçit bulunup bulunmadığını ve AutoAuth akışının çalışıp çalışmadığını doğrulayamadık.</p>',
        ],
    ]);
    $data['excerpt'] = $degistir((string) ($data['excerpt'] ?? ''), [
        ['2018 sonrası FCA araçlarında kod okunur ama silinmez', 'SGW’li FCA araçlarında kod okunur ama silinmez'],
    ]);
    $data['summary'] = $degistir((string) ($data['summary'] ?? ''), [
        [
            'FCA SGW (Security Gateway), 2018 ve sonrası model yılı FCA araçlarının çoğunda OBD soketi ile araç ağı arasına yerleştirilmiş bir güvenlik duvarıdır.',
            'FCA SGW (Security Gateway), OBD soketi ile araç ağı arasına yerleştirilmiş bir güvenlik duvarıdır; ABD’de 2018 ve sonrası model yılı FCA araçlarının çoğunda, Avrupa’da bağlantı özellikli bazı FCA araçlarında bulunur.',
        ],
        [
            'Kilidi açmak için ücretli bir AutoAuth hesabı',
            'Kuzey Amerika’da kilidi açmak için ücretli bir AutoAuth hesabı',
        ],
    ]);
    if ($data !== $once) {
        $kaynak = 'https://www.technicalinformation.fiat.com/tech-info-web/web/easyAccess.do';
        $sources = is_array($data['sources'] ?? null) ? $data['sources'] : [];
        if (!in_array($kaynak, array_column($sources, 'url'), true)) {
            $sources[] = ['title' => 'Stellantis – Teknik bilgi portalı, Secure Gateway erişimi (Aralık 2026)', 'url' => $kaynak];
        }
        $data['sources'] = $sources;
    }
    if ($data === $once) {
        return;
    }
    $now = gmdate('Y-m-d\\TH:i:s\\Z');
    $pdo->prepare('UPDATE posts SET data = ?, updated_at = ? WHERE id = ?')->execute([json_encode($data, JSON_UNESCAPED_UNICODE), $now, (int) $row['id']]);
    $v = (int) ($pdo->query("SELECT value FROM meta WHERE key = 'content_version'")->fetchColumn() ?: 0) + 1;
    $m = $pdo->prepare('INSERT INTO meta (key, value) VALUES (?, ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value');
    $m->execute(['content_version', (string) $v]);
    $m->execute(['content_updated_at', $now]);
}

/**
 * Vergi levhasıyla uyum (2026-11-21): Ayarlar'daki adres eski "No: 16D" ise "No: 16 A" yapılır, vergi dairesi ve
 * numarası boşsa levhadaki bilgiler yazılır; yasal sayfalarda elle yazılmış eski adres {{ADRES}} alanına çevrilir
 * (adres artık yalnızca Ayarlar'dan gelir). Panelde zaten değiştirilmiş değerlere dokunmaz. Yeni kurulumda
 * (ürün yokken) çalışmaz: başlangıç içeriği zaten güncel. Yalnızca PDO kullanır.
 */
function db_firma_bilgisi_2026_11(PDO $pdo): void
{
    if ((int) $pdo->query('SELECT COUNT(*) FROM products')->fetchColumn() === 0) {
        return;
    }
    $eski = 'Kazımdirik Mah. 364/1 Sok. No: 16D, 35100 Bornova / İzmir';
    $now = gmdate('Y-m-d\\TH:i:s\\Z');
    $degisti = false;

    $raw = $pdo->query("SELECT value FROM settings WHERE key = 'site'")->fetchColumn();
    $s = $raw ? (json_decode((string) $raw, true) ?: []) : [];
    $once = $s;
    if (($s['address'] ?? $eski) === $eski) {
        $s['address'] = 'Kazımdirik Mah. 364/1 Sok. No: 16 A, 35100 Bornova / İzmir';
    }
    if (trim((string) ($s['taxOffice'] ?? '')) === '' && trim((string) ($s['taxNumber'] ?? '')) === '') {
        $s['taxOffice'] = 'Hasan Tahsin';
        $s['taxNumber'] = '4610917318';
    }
    if ($s !== $once) {
        $st = $pdo->prepare("INSERT INTO settings (key, value) VALUES ('site', ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value");
        $st->execute([json_encode($s, JSON_UNESCAPED_UNICODE)]);
        $degisti = true;
    }

    $up = $pdo->prepare('UPDATE pages SET data = ?, updated_at = ? WHERE id = ?');
    foreach ($pdo->query('SELECT id, data FROM pages')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $data = json_decode((string) $row['data'], true) ?: [];
        $html = (string) ($data['contentHtml'] ?? '');
        if (!str_contains($html, $eski)) {
            continue;
        }
        $data['contentHtml'] = str_replace($eski, '{{ADRES}}', $html);
        $up->execute([json_encode($data, JSON_UNESCAPED_UNICODE), $now, (int) $row['id']]);
        $degisti = true;
    }

    if ($degisti) {
        // Statik vitrin yeni bilgilerle yeniden derlensin
        $v = (int) ($pdo->query("SELECT value FROM meta WHERE key = 'content_version'")->fetchColumn() ?: 0) + 1;
        $m = $pdo->prepare('INSERT INTO meta (key, value) VALUES (?, ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value');
        $m->execute(['content_version', (string) $v]);
        $m->execute(['content_updated_at', $now]);
    }
}

/**
 * Şema adımıyla gelen içerik paketini uygular ($dir: urunler.json, gorseller.json, uploads/).
 * Kategoriler eklenir/güncellenir, görseller uploads'a kopyalanıp medyaya kaydedilir, yeni ürünler eklenir ve
 * mevcut ürünler güncellenir. Yalnızca ürünü olan veritabanında çalışır (yeni kurulumda başlangıç içeriği sonra
 * yüklenir); aynı kısa adlı ürün ya da aynı adlı görsel zaten varsa atlanır. Uygulama işlevlerine bağlı değildir:
 * eski bir adım, ileride değişen işlevlerden etkilenmesin diye yalnızca PDO kullanır.
 */
function db_icerik_uygula(PDO $pdo, string $dir): void
{
    $c = json_decode((string) @file_get_contents("$dir/urunler.json"), true);
    $gorseller = json_decode((string) @file_get_contents("$dir/gorseller.json"), true);
    if (!is_array($c) || !is_array($gorseller) || (int) $pdo->query('SELECT COUNT(*) FROM products')->fetchColumn() === 0) {
        return;
    }
    $now = gmdate('Y-m-d\\TH:i:s\\Z');
    $q = static function (string $sql, array $params = []) use ($pdo): PDOStatement {
        $st = $pdo->prepare($sql);
        $st->execute($params);
        return $st;
    };
    $json = static fn (mixed $v): string => json_encode($v, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

    foreach ($c['kategoriler'] ?? [] as $k) {
        $q('INSERT OR IGNORE INTO categories (slug, title, description, sort_order, updated_at) VALUES (?, ?, ?, ?, ?)', [$k['slug'], $k['title'], $k['description'] ?? '', (int) ($k['sortOrder'] ?? 100), $now]);
    }
    foreach ($c['kategoriGuncelle'] ?? [] as $k) {
        $q('UPDATE categories SET description = ?, updated_at = ? WHERE slug = ?', [$k['description'], $now, $k['slug']]);
    }

    // Görseller: dosyalar (ve boyut varyantları) uploads'a kopyalanır; var olan dosyaya dokunulmaz
    $uploads = DATA_DIR . '/uploads';
    if (!is_dir($uploads) && !@mkdir($uploads, 0755, true)) {
        throw new RuntimeException('uploads klasörü oluşturulamadı');
    }
    $medya = [];
    foreach ($gorseller as $key => $m) {
        $base = (string) preg_replace('/\.webp$/', '', $m['file']);
        foreach ([$m['file'], ...array_map(static fn ($w) => "$base-$w.webp", $m['variants'])] as $f) {
            if (!is_file("$uploads/$f")) {
                if (!@copy("$dir/uploads/$f", "$uploads/$f")) {
                    throw new RuntimeException("Görsel kopyalanamadı: $f");
                }
                @chmod("$uploads/$f", 0644);
            }
        }
        $q('INSERT OR IGNORE INTO media (file, alt, width, height, mime, variants, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)', [$m['file'], $c['gorseller'][$key] ?? '', (int) $m['width'], (int) $m['height'], 'image/webp', $json($m['variants']), $now]);
        $medya[$key] = (int) $q('SELECT id FROM media WHERE file = ?', [$m['file']])->fetchColumn();
    }
    $gorsel = static fn (mixed $key): ?int => is_string($key) ? ($medya[$key] ?? null) : null;

    $alanlar = array_flip(['modelName', 'badge', 'tagline', 'summary', 'gallery', 'sku', 'vehicleTypes', 'capabilities', 'keyFigures', 'highlights', 'specs', 'compare', 'boxContents', 'sections', 'descriptionHtml', 'faqs', 'seo']);
    foreach ($c['urunler'] ?? [] as $p) {
        if ($q('SELECT 1 FROM products WHERE slug = ?', [$p['slug']])->fetchColumn()) {
            continue;
        }
        $p['gallery'] = array_values(array_filter(array_map($gorsel, $p['gallery'])));
        $p['seo']['image'] = $gorsel($p['seo']['image'] ?? null);
        foreach ($p['sections'] as $i => $b) {
            if (array_key_exists('image', $b)) {
                $p['sections'][$i]['image'] = $gorsel($b['image']);
            }
        }
        $kategori = $q('SELECT id FROM categories WHERE slug = ?', [$p['kategori'] ?? ''])->fetchColumn();
        $q(
            'INSERT INTO products (slug, title, data, price_usd, compare_at_usd, stock_status, stock_quantity, published, featured, category_id, sort_order, created_at, updated_at) VALUES (?, ?, ?, ?, NULL, ?, NULL, 1, 0, ?, ?, ?, ?)',
            [$p['slug'], $p['title'], $json(array_intersect_key($p, $alanlar) + ['legacyId' => null]), (float) $p['priceUsd'], $p['stockStatus'] ?? 'in_stock', $kategori === false ? null : (int) $kategori, (int) ($p['sortOrder'] ?? 100), $now, $now],
        );
    }

    // Mevcut ürünler: fiyat, veri alanları (seo birleştirilir) ve başlığı eşleşen tanıtım bölümlerinin metni
    foreach ($c['guncelle'] ?? [] as $g) {
        $row = $q('SELECT id, data, price_usd FROM products WHERE slug = ?', [$g['slug']])->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            continue;
        }
        $data = json_decode((string) $row['data'], true) ?: [];
        foreach ($g['veri'] ?? [] as $k => $v) {
            $data[$k] = $k === 'seo' && is_array($data['seo'] ?? null) ? array_replace($data['seo'], $v) : $v;
        }
        foreach ($g['bolumMetinleri'] ?? [] as $b) {
            foreach ($data['sections'] ?? [] as $i => $s) {
                if (($s['type'] ?? '') === 'feature' && ($s['heading'] ?? '') === $b['baslik']) {
                    $data['sections'][$i]['body'] = $b['metin'];
                }
            }
        }
        $q('UPDATE products SET data = ?, price_usd = ?, updated_at = ? WHERE id = ?', [$json($data), (float) ($g['priceUsd'] ?? $row['price_usd']), $now, (int) $row['id']]);
    }

    // Statik vitrin yeni içerikle yeniden derlensin.
    $v = (int) ($pdo->query("SELECT value FROM meta WHERE key = 'content_version'")->fetchColumn() ?: 0) + 1;
    $up = $pdo->prepare('INSERT INTO meta (key, value) VALUES (?, ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value');
    $up->execute(['content_version', (string) $v]);
    $up->execute(['content_updated_at', $now]);
}
