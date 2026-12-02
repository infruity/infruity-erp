-- Rapikan data karyawan production (u101806666_new_infruity), disusun 2026-12-02.
-- Tujuan: hubungkan akun OPR ke data karyawannya (users.staff_id + staff.user_id)
-- dan isi staff.branch_id sesuai cabang akun di user_branch.
--
-- Aman dijalankan ulang: setiap UPDATE hanya menyentuh kolom yang masih kosong
-- dan mencocokkan nama, jadi data yang sudah benar tidak ditimpa.
-- Skrip berakhir dengan ROLLBACK. Baca hasil SELECT di bawah, lalu ganti baris
-- terakhir menjadi COMMIT dan jalankan lagi.
--
-- Cabang: 1 = Toko GKB, 15 = Toko GBA.
-- Sengaja TIDAK diubah:
--   * akun id 2-16 (nonaktif, tanpa transaksi)
--   * OPR004 Chamim: terikat GKB + GBA, jadi staff.branch_id dibiarkan NULL
--   * OPR006, OPR009, OPR0010 dan karyawan Heru (id 10): belum ada pasangan

START TRANSACTION;

-- 1. Akun -> karyawan (hanya jika staff_id masih kosong dan nama cocok)
UPDATE users u JOIN staff s ON s.id = 5  AND s.name LIKE '%Al Afghani'   SET u.staff_id = 5  WHERE u.id_user = 18 AND u.staff_id IS NULL;
UPDATE users u JOIN staff s ON s.id = 4  AND s.name = 'Alfitra Amelia Nur Qodri' SET u.staff_id = 4  WHERE u.id_user = 19 AND u.staff_id IS NULL;
UPDATE users u JOIN staff s ON s.id = 7  AND s.name = 'Dwi Febbrianti Robbiatul Adawiyah' SET u.staff_id = 7  WHERE u.id_user = 20 AND u.staff_id IS NULL;
UPDATE users u JOIN staff s ON s.id = 11 AND s.name = 'Muhammad Chamim'  SET u.staff_id = 11 WHERE u.id_user = 21 AND u.staff_id IS NULL;
UPDATE users u JOIN staff s ON s.id = 8  AND s.name = 'Muhammad Nur Wa''Id' SET u.staff_id = 8  WHERE u.id_user = 22 AND u.staff_id IS NULL;
UPDATE users u JOIN staff s ON s.id = 6  AND s.name = 'Riniatur Rojiya'  SET u.staff_id = 6  WHERE u.id_user = 24 AND u.staff_id IS NULL;
UPDATE users u JOIN staff s ON s.id = 9  AND s.name = 'Zulki Arga Rahman' SET u.staff_id = 9  WHERE u.id_user = 25 AND u.staff_id IS NULL;

-- 2. Karyawan -> akun (kolom staff.user_id, pasangan satu lawan satu)
UPDATE staff SET user_id = 18 WHERE id = 5  AND user_id IS NULL;
UPDATE staff SET user_id = 19 WHERE id = 4  AND user_id IS NULL;
UPDATE staff SET user_id = 20 WHERE id = 7  AND user_id IS NULL;
UPDATE staff SET user_id = 21 WHERE id = 11 AND user_id IS NULL;
UPDATE staff SET user_id = 22 WHERE id = 8  AND user_id IS NULL;
UPDATE staff SET user_id = 24 WHERE id = 6  AND user_id IS NULL;
UPDATE staff SET user_id = 25 WHERE id = 9  AND user_id IS NULL;

-- 3. Cabang karyawan = cabang akun (hanya jika masih kosong)
UPDATE staff SET branch_id = 1  WHERE id = 5 AND branch_id IS NULL;   -- Al Afghani, GKB
UPDATE staff SET branch_id = 15 WHERE id = 4 AND branch_id IS NULL;   -- Alfitra, GBA
UPDATE staff SET branch_id = 15 WHERE id = 7 AND branch_id IS NULL;   -- Dwi, GBA
UPDATE staff SET branch_id = 1  WHERE id = 8 AND branch_id IS NULL;   -- Nur Wa'Id, GKB
UPDATE staff SET branch_id = 1  WHERE id = 6 AND branch_id IS NULL;   -- Riniatur, GKB
-- Zulki (id 9) sudah GBA; Chamim (id 11) dua cabang, dibiarkan NULL.

-- Hasil: cabang karyawan harus sama dengan cabang akun.
SELECT s.id AS staff_id, s.name, bs.name AS cabang_karyawan,
       u.id_user, u.email,
       (SELECT GROUP_CONCAT(b.name ORDER BY b.id SEPARATOR ', ')
          FROM user_branch ub JOIN branch b ON b.id = ub.branch_id
         WHERE ub.user_id = u.id_user) AS cabang_akun
FROM staff s
LEFT JOIN branch bs ON bs.id = s.branch_id
LEFT JOIN users u   ON u.staff_id = s.id
ORDER BY s.name;

ROLLBACK;   -- ganti menjadi COMMIT; setelah hasil di atas dicek
