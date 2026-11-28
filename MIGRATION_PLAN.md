# แผนย้ายระบบไป hosting `material.rdf.or.th` (Plesk)

ร่างเมื่อ: 28 พ.ย. 2569 · อ้างอิง: `DEVELOPMENT_PLAN.md`, `WORK_LOG.md`

## 1. สภาพปัจจุบัน vs ปลายทาง

| ส่วน | ตอนนี้ | Hosting ใหม่ (Plesk) |
|---|---|---|
| Frontend | `index.html` บน GitHub Pages (`somchaimontha.github.io/RDF-material/`) | ไฟล์ static ใน `httpdocs` (มี Git deploy ผูก repo แล้ว — last commit `b028cb1`) |
| Backend/API | Apps Script `code.gs` (~1,950 บรรทัด, 37 ฟังก์ชัน API ใน `API_FUNCTIONS`) | PHP 8.3 |
| ฐานข้อมูล | Google Sheets 7 ชีต (ครุภัณฑ์, BorrowReturn, Staff, ErrorLog, FundingSources, LocationOptions, LoginHistory) | MySQL/MariaDB (เมนู Databases) |
| ไฟล์แนบ (รูป/ใบเสร็จ) | Google Drive (แชร์ลิงก์สาธารณะ) | โฟลเดอร์ `uploads/` บนเซิร์ฟเวอร์ |
| Session / rate limit | `CacheService` | ตารางใน DB |
| ตั้งค่าระบบ / Client ID | `PropertiesService` | ไฟล์ config นอก `httpdocs` + ตาราง settings |
| อีเมลแจ้งเกินกำหนดคืน | `MailApp` | SMTP ของ Plesk (Mail) / PHPMailer |
| งานตั้งเวลา | Apps Script trigger | Plesk Scheduled Tasks (cron) |
| QR code | URL GitHub Pages + `api.qrserver.com` | URL `material.rdf.or.th` |

ข้อดีที่ได้: ไม่ต้องเจอปัญหา Apps Script "HTML แทน JSON"/timeout ที่ frontend ต้อง retry อยู่ตอนนี้,
เร็วขึ้น, ไม่ต้อง deploy เวอร์ชันใหม่ทุกครั้ง, query/รายงานทำได้ง่ายด้วย SQL

## 2. แนวทางที่แนะนำ: ย้ายเป็น 2 ระยะ

ทำทีละระยะเพื่อลดความเสี่ยง ระบบใช้งานได้ตลอด

### ระยะ A — ย้ายเฉพาะ frontend (ใช้เวลาน้อย, ความเสี่ยงต่ำ)

Backend ยังเป็น Apps Script + Sheets เหมือนเดิม แค่เปลี่ยนที่อยู่หน้าเว็บ

1. **SSL ก่อน** — Plesk แจ้ง "Security can be improved" → SSL/TLS Certificates → ออก Let's Encrypt
   ครอบ `material.rdf.or.th` (+ `www`) และเปิด "Redirect HTTP → HTTPS" (กล้องสแกน QR ต้องใช้ HTTPS)
2. **ตั้ง Git deploy ให้ปลอดภัย** — repo ตอนนี้มี `.claude/settings.local.json`, `*.md`, `commit-th.ps1`
   ที่จะถูก deploy ขึ้น `httpdocs` ด้วย
   - แนะนำ: ย้ายไฟล์เว็บไปไว้ในโฟลเดอร์ `public/` แล้วตั้ง Plesk Git ให้ deploy เฉพาะโฟลเดอร์นั้น
     หรือเพิ่ม `.htaccess` ปฏิเสธการเข้าถึงไฟล์ที่ไม่ใช่เว็บ
   - เลือกโหมด deploy อัตโนมัติ (webhook จาก GitHub) หรือกด Pull เอง
3. **แก้ `code.gs`** — `GITHUB_PAGES_URL` → `https://material.rdf.or.th/` แล้ว deploy เวอร์ชันใหม่
   (แจ้ง/บันทึกเวอร์ชันตามข้อตกลง)
4. **สร้าง QR ใหม่** — เรียก `regenerateAllQrCodes` (admin) ให้คอลัมน์ `qrcode` ชี้โดเมนใหม่
5. **ป้าย QR ที่พิมพ์ติดของไปแล้ว** — ห้ามปิด GitHub Pages ทันที ให้แทน `index.html` ที่ GitHub Pages
   ด้วยหน้า redirect ที่ส่งต่อ query string (`?action=viewItem&id=...`) ไป `material.rdf.or.th`
   → ป้ายเก่ายังสแกนได้ตลอด ไม่ต้องพิมพ์ใหม่
6. **Google Sign-In** — Google Cloud Console → OAuth Client → Authorized JavaScript origins
   เพิ่ม `https://material.rdf.or.th`
7. ทดสอบ: login (รหัสผ่าน + Google), สแกน QR, ยืม-คืน, อัปโหลดรูป, พิมพ์ป้าย, บนมือถือ

#### ขั้นตอนปฏิบัติระยะ A (เรียงตามลำดับ — ห้ามสลับ)

เตรียมใน repo แล้ว: `public/index.html` + `public/logo.png` (สำเนาหน้าเว็บ),
`deploy/github-pages-redirect.html` (หน้า redirect), `code.gs` แก้ URL แล้วแต่ **ยังไม่ deploy**

| # | ใครทำ | ขั้นตอน |
|---|---|---|
| 1 | Git | commit + push `public/`, `deploy/`, แผนนี้ (หน้า GitHub Pages ยังเป็นแอปเดิม ไม่กระทบผู้ใช้) |
| 2 | Plesk | SSL/TLS Certificates → Let's Encrypt (`material.rdf.or.th` + `www`) → เปิด redirect HTTP→HTTPS |
| 3 | Plesk | Hosting & DNS → Hosting Settings → **Document root** = `httpdocs/public` (ไฟล์อื่นของ repo จะอยู่นอกเว็บ) |
| 4 | Plesk | Git → Pull / deploy ให้ได้ commit ล่าสุด (แนะนำเปิด auto-deploy ผ่าน webhook ของ GitHub) |
| 5 | ทดสอบ | เปิด `https://material.rdf.or.th/` → login ด้วยรหัสผ่าน, ดูรายการ, เปิด `?action=viewItem&id=<รหัสจริง>` |
| 6 | Google Cloud | OAuth Client → Authorized JavaScript origins เพิ่ม `https://material.rdf.or.th` → ทดสอบปุ่ม Google Sign-In |
| 7 | Apps Script | deploy `code.gs` เวอร์ชันใหม่ (v37) บน deployment เดิม → admin เรียก `regenerateAllQrCodes` |
| 8 | Git | คัดลอก `deploy/github-pages-redirect.html` ทับ `index.html` ที่ root → commit + push (GitHub Pages กลายเป็นหน้า redirect) |
| 9 | ทดสอบ | สแกนป้าย QR เก่า 1 ใบ → ต้องไปที่ material.rdf.or.th และเปิดรายการถูกชิ้น; ทดสอบบนมือถือ |
| 10 | Git | ลบ `logo.png` ที่ root ได้; ต่อจากนี้แก้หน้าเว็บที่ `public/index.html` เท่านั้น |

ระหว่างข้อ 1–8 มี `index.html` 2 ชุด (root กับ `public/`) — ถ้าต้องแก้หน้าเว็บช่วงนี้ให้แก้ทั้งสองไฟล์

### ระยะ B — ย้าย backend เป็น PHP + MySQL

หลักการสำคัญ: **คง API contract เดิม** (`GET ?fn=...` / `POST {fn, payload}` → `{success, data|message}`)
→ frontend แก้แค่ `API_URL` (`index.html:1780`) เป็น `/api/index.php` จุดเดียว

**B1. โครงสร้างบนเซิร์ฟเวอร์**
```
/var/www/vhosts/material.rdf.or.th/
├── private/config.php      ← DB password, GOOGLE_CLIENT_ID, SMTP (นอก httpdocs, ไม่อยู่ใน git)
├── private/uploads/        ← ไฟล์แนบ เสิร์ฟผ่าน PHP ตรวจสิทธิ์/หรือ httpdocs/uploads แบบห้าม execute
└── httpdocs/
    ├── index.html, logo.png
    └── api/index.php       ← dispatcher + ฟังก์ชันพอร์ตจาก code.gs
```
- โค้ด PHP ไม่มีความลับในตัว จึงอยู่ใน repo ได้ — แต่ควรพิจารณาทำ repo เป็น private
- ใช้ PDO + prepared statements ทุก query

**B2. ออกแบบตาราง (map จากชีต)**
`assets`, `asset_history`, `staff`, `funding_sources`, `location_options`, `login_history`,
`error_log`, `sessions`, `rate_limits`, `settings`
- `assets.inventory_id` UNIQUE (แก้ปัญหารหัสซ้ำที่ต้องมี `fixDuplicateInventoryIds` ได้ถาวร)
- `borrowLedger` (JSON ในเซลล์) → คอลัมน์ JSON หรือตาราง `borrow_ledger` แยก
- `allowedDorms` → คอลัมน์ JSON / ตารางเชื่อม
- ใช้ `utf8mb4` + timezone `Asia/Bangkok`
- `LockService` → transaction + `SELECT ... FOR UPDATE` ตอนออกรหัสครุภัณฑ์/ยืม-คืน

**B3. พอร์ตฟังก์ชัน (37 ตัว) แบ่งกลุ่ม**
1. Auth: `login`, `loginWithGoogle` (ตรวจ id_token ผ่าน tokeninfo หรือ JWT), `logout`, session, rate limit,
   `changePassword`, profile
2. Staff/ตั้งค่า: บัญชี, สิทธิ์หอพัก, funding sources, locations, system settings
3. Assets: `getAssets`, `getAssetById`, add/update/delete, `addBulkAssets`, อัปโหลดไฟล์
4. ยืม-คืน + ประวัติ: `borrowAsset`, `returnAsset`, ledger, `getFullHistory`
5. Log/รายงาน: error log, login history, `checkOverdueAndNotify`

**รหัสผ่าน:** รูปแบบเดิม `sha256:<hex>` (ไม่มี salt) — PHP ตรวจได้ด้วย `hash('sha256', ...)`
จึงย้ายบัญชีได้โดยผู้ใช้ไม่ต้องตั้งรหัสใหม่ แล้วอัปเกรดเป็น `password_hash()` (bcrypt/argon2)
อัตโนมัติตอน login สำเร็จครั้งถัดไป

**B4. ย้ายข้อมูล (สคริปต์ครั้งเดียว)**
- Export แต่ละชีตเป็น CSV (หรือให้ Apps Script ส่ง JSON) → สคริปต์ PHP import เข้า MySQL
- ไฟล์ใน Drive: ดาวน์โหลดทั้งโฟลเดอร์ → วางใน uploads → สคริปต์เปลี่ยน URL ในคอลัมน์รูป/ใบเสร็จ
  จาก `drive.google.com/...` เป็น path ใหม่ (หรือคงลิงก์ Drive เดิมไว้สำหรับไฟล์เก่าในช่วงแรก)
- ตรวจนับ: จำนวนแถวแต่ละตาราง = จำนวนแถวในชีต, สุ่มเทียบ 20 รายการ

**B5. งานเบื้องหลัง**
- Plesk Scheduled Tasks: รัน `php private/cron/overdue.php` ทุกเช้า (แทน trigger)
- สร้างกล่อง `noreply@material.rdf.or.th` ใน Mail + ตั้ง SPF/DKIM ใน Hosting & DNS
- Backup & Restore: ตั้ง backup รายวัน (DB + uploads) และ export สำรองเป็นระยะ

**B6. ทดสอบคู่ขนาน → สลับระบบ (cutover)**
1. ทำบน subdomain ทดสอบ (เช่น `staging.material.rdf.or.th`) หรือ path `/api-test/`
2. Import ข้อมูลชุดทดสอบ, ไล่ทดสอบทุกเมนู/ทุกบทบาท (staff/admin, สิทธิ์ตามหอพัก)
3. วันสลับ: ประกาศงดใช้งานช่วงสั้นๆ → ตั้ง Sheet เป็น read-only → import ข้อมูลล่าสุด
   → เปลี่ยน `API_URL` → push → ทดสอบซ้ำ
4. แผนถอยกลับ: เปลี่ยน `API_URL` กลับเป็น Apps Script (เก็บ deployment เดิมไว้อย่างน้อย 1 เดือน,
   ห้ามลบ Sheet/Drive)

## 3. สิ่งที่ต้องเตรียม / ขอจากผู้ดูแล hosting

- [ ] สิทธิ์สร้าง MySQL database + user
- [ ] ยืนยันว่า PHP มี extension: `pdo_mysql`, `mbstring`, `curl`, `fileinfo`, `openssl`
- [ ] `upload_max_filesize` / `post_max_size` ≥ 15M (ไฟล์ 10 MB + base64 โต ~33%)
- [ ] ใช้ส่งอีเมลจากโดเมนได้ (SMTP) + SPF/DKIM
- [ ] DNS ของ `material.rdf.or.th` ชี้มา `147.50.228.22` แล้ว (ต้องยืนยันก่อนออก SSL)
- [ ] วิธีเข้าถึง: Git (มีแล้ว), FTP/SSH สำหรับวาง `private/config.php`

## 4. ความเสี่ยงที่ต้องระวัง

| ความเสี่ยง | วิธีรับมือ |
|---|---|
| ป้าย QR เก่าชี้ GitHub Pages | หน้า redirect บน GitHub Pages ถาวร |
| ไฟล์ที่ไม่ควรเปิดเผยถูก deploy ขึ้นเว็บ | deploy เฉพาะ `public/` + ไม่เก็บความลับใน repo |
| ข้อมูลเปลี่ยนระหว่างย้าย | freeze Sheet ช่วง cutover |
| รหัสผ่าน hash เดิมอ่อน (ไม่มี salt) | rehash เป็น `password_hash()` ตอน login |
| ไฟล์อัปโหลดถูกใช้รันสคริปต์ | ตรวจ MIME จริง, ตั้งชื่อใหม่, ห้าม execute ในโฟลเดอร์ uploads |
| เซิร์ฟเวอร์ล่ม/ข้อมูลหาย | Backup อัตโนมัติรายวัน + ทดลอง restore 1 ครั้ง |

## 5. ลำดับงานโดยสรุป

1. SSL + จัด Git deploy (`public/`) → 2. ระยะ A ย้าย frontend + redirect + QR ใหม่ + OAuth origin
→ 3. สร้าง DB + โครง PHP API → 4. พอร์ตฟังก์ชันทีละกลุ่ม (Auth → Settings → Assets → ยืม-คืน → Log)
→ 5. สคริปต์ย้ายข้อมูล + ไฟล์ → 6. ทดสอบบน staging → 7. Cutover → 8. เฝ้าดู 1 เดือนแล้วค่อยปิด Apps Script
