# แผนย้ายระบบไป hosting `material.rdf.or.th` (Plesk)

อัปเดต: 28 พ.ย. 2569 · อ้างอิง: `DEVELOPMENT_PLAN.md`, `WORK_LOG.md`

## 1. สรุป

ย้ายทั้งระบบออกจาก Google มาอยู่บน hosting ของมูลนิธิ ติดตั้งด้วยตัวติดตั้ง `install.php`

| ส่วน | เดิม | ใหม่ (ทำเสร็จแล้วใน repo) |
|---|---|---|
| หน้าเว็บ | `index.html` บน GitHub Pages | `public/index.html` (เรียก API ที่ `api/index.php` บนโดเมนเดียวกัน) |
| Backend/API | Apps Script `code.gs` | PHP `app/` — พอร์ตครบ 35 คำสั่ง รับส่งข้อมูลรูปแบบเดิมทุกอย่าง |
| ฐานข้อมูล | Google Sheets 7 ชีต | MySQL/MariaDB (ดู/แก้ผ่าน **phpMyAdmin** ใน Plesk) |
| ไฟล์รูป/ใบเสร็จ | Google Drive | `storage/uploads/` (นอกเว็บ เสิร์ฟผ่าน `api/file.php`) |
| Session / ล็อกกันเดารหัส | CacheService | ตาราง `sessions`, `kv_cache` |
| ค่าตั้ง (Google Client ID) | Script Properties | ตาราง `settings` |
| อีเมลแจ้งเกินกำหนดคืน | MailApp + trigger | PHP `mail()` + Plesk Scheduled Tasks (`app/cron/overdue.php`) |
| QR code | ชี้ GitHub Pages | ชี้ `https://material.rdf.or.th/` (สร้างใหม่ให้อัตโนมัติตอนนำเข้า) |

### ตารางในฐานข้อมูล (phpMyAdmin)

| ตาราง | มาจากชีต |
|---|---|
| `assets` | รายการสิ่งของในหอพักRDFวก |
| `history` | BorrowReturn |
| `staff` | Staff |
| `funding_sources` / `location_options` | FundingSources / LocationOptions |
| `login_history` / `error_log` | LoginHistory / ErrorLog |
| `sessions`, `kv_cache`, `settings` | (ใหม่ — ใช้ภายในระบบ) |

คอลัมน์ใช้ชื่อเดียวกับหัวตารางในชีต จึงเปิดดูใน phpMyAdmin ได้คุ้นเคย; คอลัมน์ `id` แทนเลขแถวของชีต

### โครงสร้างไฟล์บนเซิร์ฟเวอร์

```
httpdocs/                 ← Plesk Git deploy ทั้ง repo มาไว้ที่นี่
├── app/                  โค้ด PHP (มี .htaccess ปฏิเสธการเข้าถึง)
├── config/               config.php + installed.lock — install.php สร้างเอง, ไม่อยู่ใน Git
├── storage/uploads/      ไฟล์รูป/ใบเสร็จ — ไม่อยู่ใน Git
└── public/               ← Document root ของโดเมน
    ├── index.html, logo.png
    ├── api/index.php, api/file.php
    └── install.php       ตัวติดตั้ง (ล็อกตัวเองหลังติดตั้งเสร็จ)
```

## 2. ขั้นตอนติดตั้ง (เรียงตามลำดับ)

| # | ทำที่ | ขั้นตอน |
|---|---|---|
| 1 | Apps Script | deploy `code.gs` เวอร์ชันใหม่ (v37) บน deployment เดิม — เพิ่มคำสั่ง `exportAll` (อ่านอย่างเดียว ไม่กระทบระบบที่ใช้อยู่) |
| 2 | Git | commit + push โค้ดชุดนี้ (หน้า GitHub Pages ยังเป็นระบบเดิม ผู้ใช้ไม่กระทบ) |
| 3 | Plesk → SSL/TLS Certificates | ออก Let's Encrypt (`material.rdf.or.th` + `www`) และเปิด redirect HTTP→HTTPS |
| 4 | Plesk → Hosting Settings | **Document root** = `httpdocs/public` |
| 5 | Plesk → PHP Settings | `post_max_size` = 100M, `upload_max_filesize` = 100M, `memory_limit` = 256M |
| 6 | Plesk → Databases | Add Database (เช่น `rdf_material`) + ผู้ใช้/รหัสผ่าน |
| 7 | Plesk → Git | Pull ให้ได้ commit ล่าสุด |
| 8 | เบราว์เซอร์ | เปิด `https://material.rdf.or.th/install.php` **ทันทีหลัง pull** แล้วทำตาม 5 ขั้น: ตรวจเซิร์ฟเวอร์ → ใส่ข้อมูลฐานข้อมูล → ใส่ชื่อผู้ใช้/รหัสผ่าน admin ของระบบเดิมเพื่อดึงข้อมูลทุกชีต → ย้ายไฟล์จาก Drive → ล็อกตัวติดตั้ง |
| 9 | Plesk → Scheduled Tasks | Run a PHP script `httpdocs/app/cron/overdue.php` ทุกวัน 08:00 |
| 10 | Plesk → Mail | สร้างกล่อง `noreply@material.rdf.or.th` (ตามที่กรอกในตัวติดตั้ง) + เปิด DKIM |
| 11 | Google Cloud Console | OAuth Client → Authorized JavaScript origins เพิ่ม `https://material.rdf.or.th` |
| 12 | ทดสอบ | login (รหัสผ่านเดิม + Google), รายการ, สแกน QR, ยืม-คืนบางจำนวน, เพิ่ม/แก้ไข+อัปโหลดรูป, พิมพ์ป้าย, บนมือถือ |
| 13 | Plesk → Backup Manager | ตั้งสำรองรายวัน (ฐานข้อมูล + ไฟล์) |

ช่วงทดสอบ (ข้อ 8–12) ผู้ใช้ยังใช้ระบบเดิมบน GitHub Pages ได้ตามปกติ

## 3. วันย้ายจริง (cutover)

1. แจ้งงดใช้งานระบบเดิมช่วงสั้นๆ
2. ลบไฟล์ `config/installed.lock` (Plesk → Files) → เปิด `install.php` → ใส่รหัสผ่านฐานข้อมูลเดิม
   → ติ๊ก "ลบข้อมูลเดิมแล้วนำเข้าใหม่" → ดึงข้อมูลล่าสุดจาก Google Sheets → ย้ายไฟล์ Drive → ล็อก
3. คัดลอก `deploy/github-pages-redirect.html` ทับ `index.html` ที่ root ของ repo → commit + push
   → GitHub Pages กลายเป็นหน้า redirect: ป้าย QR ที่พิมพ์ไปแล้วสแกนแล้วไปเว็บใหม่อัตโนมัติ ไม่ต้องพิมพ์ใหม่
4. ทดสอบสแกนป้าย QR เก่า 1 ใบ
5. แผนถอยกลับ: เปลี่ยน root `index.html` กลับเป็นไฟล์เดิม (git revert) — Apps Script/Sheets ยังอยู่ครบ
   เก็บไว้อย่างน้อย 1 เดือนก่อนปิด

หลัง cutover ให้แก้หน้าเว็บที่ `public/index.html` เท่านั้น (root `index.html` เป็นแค่หน้า redirect)

## 4. สิ่งที่เปลี่ยนไปจากระบบเดิม

- รหัสผ่านทุกคนใช้ของเดิมได้ ระบบอัปเกรดการเก็บรหัสเป็น bcrypt ให้อัตโนมัติเมื่อ login ครั้งแรก
- ไฟล์ที่อัปโหลดใหม่ตรวจชนิดจากเนื้อไฟล์จริง (ไม่เชื่อนามสกุล) และเก็บนอกเว็บ
- Login ด้วย Google ถูกบันทึกในประวัติเข้าสู่ระบบด้วย (เดิมไม่บันทึก)
- รายงานรหัสซ้ำ (`fixDuplicateInventoryIds`) ส่งอีเมลถึง admin ทุกคนที่ผูกอีเมล (เดิมส่งถึงเจ้าของ Apps Script)
- ไม่มีปัญหา Apps Script ตอบช้า/ตอบเป็น HTML อีกต่อไป

## 5. ความปลอดภัยของตัวติดตั้ง

- ทำงานได้เฉพาะตอนยังไม่มี `config/installed.lock`
- ขั้นตอนหลังฐานข้อมูลต้องทำในเบราว์เซอร์เดียวกับที่ใส่รหัสผ่านฐานข้อมูลถูกต้อง
- ถ้ามี config อยู่แล้ว ต้องรู้รหัสผ่านฐานข้อมูลเดิมถึงจะแก้ได้
- ดังนั้นให้รันตัวติดตั้งทันทีหลัง pull และล็อกให้เสร็จ

## 6. การทดสอบที่ทำแล้ว (ในเครื่อง, PHP 8.0 + MariaDB 10.4)

- ตัวติดตั้งครบทุกขั้นกับ Apps Script จำลอง: รหัสผ่านผิด, นำเข้า (คอลัมน์สลับลำดับ, แถวว่าง, รหัสซ้ำ, รายการที่ถูกลบ, ยืมแบบเดิม),
  กันนำเข้าทับโดยไม่ยืนยัน, กันเบราว์เซอร์อื่นแก้ config, ล็อกแล้วเข้าไม่ได้
- API 48 กรณี: login เดิม/อัปเกรดรหัส, สิทธิ์หอพัก, ยืม-คืนบางจำนวน, อัปโหลด/กันไฟล์ปลอม, bulk, บัญชี, แหล่งเงิน, สถานที่,
  ประวัติ, ล็อกกันเดารหัส ฯลฯ
- หน้าเว็บจริงในเบราว์เซอร์: login, แดชบอร์ด, รายการ, หน้าสแกน QR
- **ยังไม่ได้ทดสอบ:** กับ Apps Script จริง (ต้อง deploy v37 ก่อน), ส่งอีเมลจริง, ย้ายไฟล์ Drive จริง, Google Sign-In, บน Plesk จริง
