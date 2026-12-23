-- ObedPrint database schema (MySQL 5.7+/8 and MariaDB 10.4+, as shipped with XAMPP)
-- Import AFTER creating the database. See README.md.
SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

DROP TABLE IF EXISTS stock_movements, payments, order_price_changes, order_status_history,
  pending_blob_uploads, uploads, order_items, orders, price_rules, finishing_options, paper_sizes, services,
  products, product_categories, customers, admins, settings, login_attempts, sessions;

CREATE TABLE settings (
  setting_key   VARCHAR(80)  NOT NULL PRIMARY KEY,
  setting_value TEXT         NULL,
  description   VARCHAR(255) NULL,
  is_public     TINYINT(1)   NOT NULL DEFAULT 0,
  updated_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE sessions (
  id            VARCHAR(128) NOT NULL PRIMARY KEY,
  data          MEDIUMTEXT   NOT NULL,
  last_activity INT UNSIGNED NOT NULL,
  KEY idx_sessions_last_activity (last_activity)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE login_attempts (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  throttle_key CHAR(64) NOT NULL,
  attempted_at DATETIME NOT NULL,
  KEY idx_login_attempts_key_time (throttle_key, attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE admins (
  admin_id      INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  full_name     VARCHAR(120) NOT NULL,
  email         VARCHAR(190) NOT NULL,
  password_hash VARCHAR(255) NOT NULL,
  status        ENUM('active','disabled') NOT NULL DEFAULT 'active',
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_login_at DATETIME NULL,
  UNIQUE KEY uq_admins_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE customers (
  customer_id    INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  full_name      VARCHAR(120) NOT NULL,
  phone          VARCHAR(20)  NOT NULL,
  email          VARCHAR(190) NULL,
  password_hash  VARCHAR(255) NOT NULL,
  account_status ENUM('active','disabled') NOT NULL DEFAULT 'active',
  created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_login_at  DATETIME NULL,
  UNIQUE KEY uq_customers_phone (phone),
  UNIQUE KEY uq_customers_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE services (
  service_id    INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  service_name  VARCHAR(120) NOT NULL,
  description   TEXT NULL,
  category      ENUM('printing','photocopying','special') NOT NULL DEFAULT 'printing',
  sort_order    INT NOT NULL DEFAULT 0,
  active        TINYINT(1) NOT NULL DEFAULT 1,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_services_active_sort (active, sort_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE paper_sizes (
  paper_size_id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  code          VARCHAR(20) NOT NULL,
  label         VARCHAR(60) NOT NULL,
  sort_order    INT NOT NULL DEFAULT 0,
  active        TINYINT(1) NOT NULL DEFAULT 1,
  UNIQUE KEY uq_paper_sizes_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE price_rules (
  price_id       INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  service_id     INT UNSIGNED NOT NULL,
  paper_size_id  INT UNSIGNED NOT NULL,
  colour_mode    ENUM('bw','colour') NOT NULL,
  sides          ENUM('single','double') NOT NULL,
  price_basis    ENUM('page','sheet') NOT NULL DEFAULT 'page',
  unit_price     DECIMAL(10,2) NOT NULL,
  min_charge     DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  effective_from DATE NOT NULL,
  active         TINYINT(1) NOT NULL DEFAULT 1,
  CONSTRAINT fk_price_rules_service FOREIGN KEY (service_id) REFERENCES services(service_id) ON DELETE CASCADE,
  CONSTRAINT fk_price_rules_paper   FOREIGN KEY (paper_size_id) REFERENCES paper_sizes(paper_size_id),
  UNIQUE KEY uq_price_rule_combo (service_id, paper_size_id, colour_mode, sides),
  KEY idx_price_rules_lookup (service_id, active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE finishing_options (
  finishing_id  INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name          VARCHAR(120) NOT NULL,
  description   VARCHAR(255) NULL,
  charge_type   ENUM('per_order','per_copy','per_page') NOT NULL DEFAULT 'per_copy',
  charge        DECIMAL(10,2) NOT NULL,
  sort_order    INT NOT NULL DEFAULT 0,
  active        TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE product_categories (
  category_id   INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name          VARCHAR(80) NOT NULL,
  sort_order    INT NOT NULL DEFAULT 0,
  UNIQUE KEY uq_product_categories_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE products (
  product_id    INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  category_id   INT UNSIGNED NULL,
  sku           VARCHAR(40) NULL,
  product_name  VARCHAR(160) NOT NULL,
  description   TEXT NULL,
  unit_price    DECIMAL(10,2) NOT NULL,
  stock_qty     INT NOT NULL DEFAULT 0,
  low_stock_threshold INT NOT NULL DEFAULT 5,
  image_url     VARCHAR(255) NULL,
  active        TINYINT(1) NOT NULL DEFAULT 1,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_products_category FOREIGN KEY (category_id) REFERENCES product_categories(category_id) ON DELETE SET NULL,
  UNIQUE KEY uq_products_sku (sku),
  KEY idx_products_active_cat (active, category_id),
  KEY idx_products_name (product_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE orders (
  order_id        INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  order_ref       VARCHAR(24) NOT NULL,
  customer_id     INT UNSIGNED NOT NULL,
  order_type      ENUM('print','stationery') NOT NULL,
  status          ENUM('pending_review','confirmed','processing','ready_for_collection','collected','cancelled') NOT NULL DEFAULT 'pending_review',
  estimated_total DECIMAL(10,2) NOT NULL,
  final_total     DECIMAL(10,2) NULL,
  payment_status  ENUM('unpaid','partial','paid') NOT NULL DEFAULT 'unpaid',
  contact_phone   VARCHAR(20) NOT NULL,
  customer_note   VARCHAR(1000) NULL,
  cancel_reason   VARCHAR(500) NULL,
  stock_committed TINYINT(1) NOT NULL DEFAULT 0,
  order_date      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  collected_at    DATETIME NULL,
  CONSTRAINT fk_orders_customer FOREIGN KEY (customer_id) REFERENCES customers(customer_id),
  UNIQUE KEY uq_orders_ref (order_ref),
  KEY idx_orders_customer (customer_id, order_date),
  KEY idx_orders_status_date (status, order_date),
  KEY idx_orders_date (order_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE order_items (
  item_id       INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  order_id      INT UNSIGNED NOT NULL,
  service_id    INT UNSIGNED NULL,
  product_id    INT UNSIGNED NULL,
  description   VARCHAR(500) NOT NULL,
  quantity      INT UNSIGNED NOT NULL,
  unit_price    DECIMAL(10,2) NOT NULL,
  line_total    DECIMAL(10,2) NOT NULL,
  options_json  TEXT NULL,
  CONSTRAINT fk_items_order   FOREIGN KEY (order_id)   REFERENCES orders(order_id) ON DELETE CASCADE,
  CONSTRAINT fk_items_service FOREIGN KEY (service_id) REFERENCES services(service_id) ON DELETE SET NULL,
  CONSTRAINT fk_items_product FOREIGN KEY (product_id) REFERENCES products(product_id) ON DELETE SET NULL,
  KEY idx_items_order (order_id),
  KEY idx_items_product (product_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE uploads (
  upload_id     INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  order_id      INT UNSIGNED NOT NULL,
  customer_id   INT UNSIGNED NOT NULL,
  stored_name   VARCHAR(512) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  original_name VARCHAR(255) NOT NULL,
  mime_type     VARCHAR(100) NOT NULL,
  file_size     INT UNSIGNED NOT NULL,
  sha256        CHAR(64)     NOT NULL,
  uploaded_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  deleted_at    DATETIME NULL,
  CONSTRAINT fk_uploads_order    FOREIGN KEY (order_id)    REFERENCES orders(order_id) ON DELETE CASCADE,
  CONSTRAINT fk_uploads_customer FOREIGN KEY (customer_id) REFERENCES customers(customer_id),
  UNIQUE KEY uq_uploads_stored (stored_name),
  KEY idx_uploads_order (order_id),
  KEY idx_uploads_customer (customer_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE pending_blob_uploads (
  pathname      VARCHAR(950) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
  blob_url      VARCHAR(512) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
  customer_id   INT UNSIGNED NOT NULL,
  original_name VARCHAR(255) NOT NULL,
  mime_type     VARCHAR(100) NOT NULL,
  file_size     INT UNSIGNED NOT NULL,
  expires_at    DATETIME NOT NULL,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_pending_blob_customer FOREIGN KEY (customer_id) REFERENCES customers(customer_id) ON DELETE CASCADE,
  KEY idx_pending_blob_expiry (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE order_status_history (
  history_id    INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  order_id      INT UNSIGNED NOT NULL,
  changed_by_admin_id INT UNSIGNED NULL,
  old_status    VARCHAR(30) NULL,
  new_status    VARCHAR(30) NOT NULL,
  note          VARCHAR(500) NULL,
  changed_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_hist_order FOREIGN KEY (order_id) REFERENCES orders(order_id) ON DELETE CASCADE,
  CONSTRAINT fk_hist_admin FOREIGN KEY (changed_by_admin_id) REFERENCES admins(admin_id) ON DELETE SET NULL,
  KEY idx_hist_order (order_id, changed_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE order_price_changes (
  change_id     INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  order_id      INT UNSIGNED NOT NULL,
  admin_id      INT UNSIGNED NULL,
  old_total     DECIMAL(10,2) NULL,
  new_total     DECIMAL(10,2) NOT NULL,
  reason        VARCHAR(500) NOT NULL,
  changed_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_pc_order FOREIGN KEY (order_id) REFERENCES orders(order_id) ON DELETE CASCADE,
  CONSTRAINT fk_pc_admin FOREIGN KEY (admin_id) REFERENCES admins(admin_id) ON DELETE SET NULL,
  KEY idx_pc_order (order_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE payments (
  payment_id    INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  order_id      INT UNSIGNED NOT NULL,
  amount        DECIMAL(10,2) NOT NULL,
  method        VARCHAR(40) NOT NULL,
  received_by_admin_id INT UNSIGNED NULL,
  paid_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  note          VARCHAR(255) NULL,
  CONSTRAINT fk_pay_order FOREIGN KEY (order_id) REFERENCES orders(order_id) ON DELETE CASCADE,
  CONSTRAINT fk_pay_admin FOREIGN KEY (received_by_admin_id) REFERENCES admins(admin_id) ON DELETE SET NULL,
  KEY idx_pay_order (order_id),
  KEY idx_pay_paid_at (paid_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE stock_movements (
  movement_id   INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  product_id    INT UNSIGNED NOT NULL,
  admin_id      INT UNSIGNED NULL,
  order_id      INT UNSIGNED NULL,
  movement_type ENUM('restock','adjustment','order_commit','order_release') NOT NULL,
  quantity      INT NOT NULL,
  reason        VARCHAR(255) NULL,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_sm_product FOREIGN KEY (product_id) REFERENCES products(product_id) ON DELETE CASCADE,
  CONSTRAINT fk_sm_admin   FOREIGN KEY (admin_id)   REFERENCES admins(admin_id) ON DELETE SET NULL,
  CONSTRAINT fk_sm_order   FOREIGN KEY (order_id)   REFERENCES orders(order_id) ON DELETE SET NULL,
  KEY idx_sm_product (product_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;
