# TMT Drug Catalog Checker

เว็บ PHP สำหรับอัปโหลดไฟล์ Excel drug catalog ที่ผ่านการตรวจสอบแล้ว และเทียบ `HOSPDRUGCODE` กับตาราง `jhcisdb.cdrug.drugcode` จากนั้นตรวจว่า `TMTID` ในไฟล์ตรงกับ `cdrug.tmtcode` หรือไม่

## การใช้งาน

1. เปิดผ่าน Laragon: `http://localhost/check_tmt_price/`
2. ตรวจหรือแก้ไขค่าฐานข้อมูลในแผง `ฐานข้อมูล`
3. เลือกว่าจะตรวจ `TMT`, `รหัสยา 24 หลัก`, `ราคายา` หรือเลือกหลายรายการพร้อมกัน
4. อัปโหลดไฟล์ `.xlsx` เช่น `APPROVED_05957_202605141.xlsx`
5. ระบบจะแสดงผลเฉพาะรายการที่ `HOSPDRUGCODE` ตรงกับ `cdrug.drugcode`
6. ระบบเทียบข้อมูลตามรายการที่เลือก:
   - `TMTID` เทียบกับ `cdrug.tmtcode`
   - `NDC24` เทียบกับ `cdrug.drugcode24`
   - `UNITPRICE` เทียบกับ `cdrug.sell`
7. ใช้ตัวกรองผลตรวจ, `drugflag` และ `drugtype` เพื่อคัดรายการ

## ค่าเริ่มต้นฐานข้อมูล

ไฟล์ตั้งค่าอยู่ที่ `config/config.json`

```json
{
  "host": "localhost",
  "database": "jhcisdb",
  "username": "root",
  "password": "123456",
  "port": 3333,
  "charset": "utf8mb4"
}
```

## โครงสร้างหลัก

- `index.php` หน้าเว็บหลัก รับอัปโหลดไฟล์ บันทึก config และแสดงผล
- `src/ExcelReader.php` อ่านไฟล์ `.xlsx` โดยไม่พึ่ง Composer
- `src/DrugMatcher.php` เทียบข้อมูล Excel กับ `cdrug`
- `src/Database.php` เชื่อมต่อ MySQL ด้วย PDO
- `assets/app.css` และ `assets/app.js` หน้าตาและ filter ฝั่ง browser

## หมายเหตุ

ระบบอ่านคอลัมน์จากชื่อหัวตาราง `HOSPDRUGCODE` และ `TMTID` เป็นหลัก ไม่ยึดตำแหน่งคอลัมน์ จึงรองรับไฟล์ที่ย้ายคอลัมน์ได้ถ้าหัวตารางยังใช้ชื่อเดิม
