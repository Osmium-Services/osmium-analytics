INSERT IGNORE INTO { TABLE }
    (visit_date, visit_hash)
VALUES
    (CURDATE(), :visit_hash)
