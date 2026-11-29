-- Copyright (C) 2026 auvo-design <r.vogel@auvo-design.de>
-- GPL v3 or later
--
-- Classification rules: a counterparty IBAN or a text in the booking marks it
-- as business (optionally with the accounting account for a various payment)
-- or as private.

CREATE TABLE llx_auvobankimport_rule (
  rowid             integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
  entity            integer DEFAULT 1 NOT NULL,
  kind              varchar(8) NOT NULL,
  pattern           varchar(255) NOT NULL,
  classification    varchar(8) NOT NULL,
  fk_soc            integer NULL,
  label             varchar(255) NULL,
  accountancy_code  varchar(32) NULL,
  date_creation     datetime NOT NULL,
  fk_user_creat     integer NULL,
  tms               timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=innodb;
