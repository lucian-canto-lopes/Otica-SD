CREATE TABLE nfe_homologation_sequences (
  company_id INT NOT NULL,
  series SMALLINT UNSIGNED NOT NULL,
  next_number INT UNSIGNED NOT NULL,
  PRIMARY KEY (company_id, series),
  FOREIGN KEY (company_id) REFERENCES companies (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE nfe_homologation_documents (
  id INT AUTO_INCREMENT PRIMARY KEY,
  company_id INT NOT NULL,
  sale_id INT NOT NULL,
  series SMALLINT UNSIGNED NOT NULL,
  number INT UNSIGNED NOT NULL,
  access_key CHAR(44) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  issuer_uf CHAR(2) NOT NULL,
  status ENUM('sending', 'pending', 'not_found', 'authorized', 'rejected', 'denied') NOT NULL,
  cstat CHAR(3) NULL,
  reason VARCHAR(500) NOT NULL DEFAULT '',
  receipt VARCHAR(20) NULL,
  protocol VARCHAR(20) NULL,
  signed_xml MEDIUMTEXT NOT NULL,
  response_xml MEDIUMTEXT NULL,
  authorized_xml MEDIUMTEXT NULL,
  response_history JSON NOT NULL,
  operation_token CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  last_sent_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_by INT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_nfe_homologation_key (access_key),
  UNIQUE KEY uq_nfe_homologation_number (company_id, series, number),
  KEY idx_nfe_homologation_sale (company_id, sale_id, id),
  FOREIGN KEY (company_id) REFERENCES companies (id),
  FOREIGN KEY (sale_id) REFERENCES sales (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
