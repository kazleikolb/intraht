-- Dokumentenablage Phase 1: Bereiche, Kategorien, Dokumente, Versionen, Tags, Freigaben, Protokoll.

CREATE TABLE departments (
  id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(120) NOT NULL,
  description VARCHAR(500) DEFAULT NULL,
  sort_order INT NOT NULL DEFAULT 0,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_department_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO departments (name, description, sort_order) VALUES ('Allgemein', 'Dokumente, die alle betreffen', 0);

CREATE TABLE department_members (
  department_id INT NOT NULL,
  user_id INT NOT NULL,
  role ENUM('lead','member') NOT NULL DEFAULT 'member',
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (department_id, user_id),
  KEY idx_dm_user (user_id),
  FOREIGN KEY (department_id) REFERENCES departments(id) ON DELETE CASCADE,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE categories (
  id INT AUTO_INCREMENT PRIMARY KEY,
  parent_id INT DEFAULT NULL,
  department_id INT DEFAULT NULL,
  name VARCHAR(120) NOT NULL,
  sort_order INT NOT NULL DEFAULT 0,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  default_confidentiality TINYINT NOT NULL DEFAULT 2,
  retention_years SMALLINT DEFAULT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  KEY idx_cat_parent (parent_id),
  KEY idx_cat_dept (department_id),
  FOREIGN KEY (parent_id) REFERENCES categories(id) ON DELETE CASCADE,
  FOREIGN KEY (department_id) REFERENCES departments(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE documents (
  id INT AUTO_INCREMENT PRIMARY KEY,
  title VARCHAR(255) NOT NULL,
  description TEXT DEFAULT NULL,
  department_id INT NOT NULL,
  category_id INT DEFAULT NULL,
  confidentiality TINYINT NOT NULL DEFAULT 2,
  status ENUM('inbox','active','trashed') NOT NULL DEFAULT 'active',
  direction ENUM('in','out','internal') DEFAULT NULL,
  document_date DATE DEFAULT NULL,
  counterparty VARCHAR(255) DEFAULT NULL,
  reference_no VARCHAR(120) DEFAULT NULL,
  expires_at DATE DEFAULT NULL,
  owner_id INT NOT NULL,
  created_by INT NOT NULL,
  trashed_at DATETIME DEFAULT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_doc_status_dept (status, department_id),
  KEY idx_doc_category (category_id),
  KEY idx_doc_owner (owner_id),
  KEY idx_doc_date (document_date),
  KEY idx_doc_expires (expires_at),
  FOREIGN KEY (department_id) REFERENCES departments(id),
  FOREIGN KEY (category_id) REFERENCES categories(id) ON DELETE SET NULL,
  FOREIGN KEY (owner_id) REFERENCES users(id),
  FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE document_versions (
  id INT AUTO_INCREMENT PRIMARY KEY,
  document_id INT NOT NULL,
  version_no INT NOT NULL,
  stored_name VARCHAR(255) NOT NULL,
  original_name VARCHAR(255) NOT NULL,
  mime VARCHAR(120) NOT NULL,
  size BIGINT NOT NULL,
  sha256 CHAR(64) NOT NULL,
  comment VARCHAR(500) DEFAULT NULL,
  uploaded_by INT NOT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_doc_version (document_id, version_no),
  FOREIGN KEY (document_id) REFERENCES documents(id) ON DELETE CASCADE,
  FOREIGN KEY (uploaded_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE tags (
  id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(60) NOT NULL,
  UNIQUE KEY uq_tag_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE document_tags (
  document_id INT NOT NULL,
  tag_id INT NOT NULL,
  PRIMARY KEY (document_id, tag_id),
  KEY idx_dt_tag (tag_id),
  FOREIGN KEY (document_id) REFERENCES documents(id) ON DELETE CASCADE,
  FOREIGN KEY (tag_id) REFERENCES tags(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE document_acl (
  id INT AUTO_INCREMENT PRIMARY KEY,
  document_id INT NOT NULL,
  principal_type ENUM('user','department') NOT NULL,
  principal_id INT NOT NULL,
  level TINYINT NOT NULL,
  expires_at DATE DEFAULT NULL,
  granted_by INT NOT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_acl (document_id, principal_type, principal_id),
  KEY idx_acl_principal (principal_type, principal_id),
  FOREIGN KEY (document_id) REFERENCES documents(id) ON DELETE CASCADE,
  FOREIGN KEY (granted_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE document_access_log (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  document_id INT DEFAULT NULL,
  user_id INT DEFAULT NULL,
  action VARCHAR(30) NOT NULL,
  detail VARCHAR(500) DEFAULT NULL,
  ip VARCHAR(45) DEFAULT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  KEY idx_dal_doc (document_id, created_at),
  KEY idx_dal_user (user_id, created_at),
  KEY idx_dal_action (action, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
