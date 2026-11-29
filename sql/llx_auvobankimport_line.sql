-- Copyright (C) 2026 auvo-design <r.vogel@auvo-design.de>
-- GPL v3 or later
--
-- One row per booking ever imported. Business bookings keep their content;
-- private ones keep only the fingerprint (status 2), so the same booking is
-- recognised in a later file without storing anything about it.

CREATE TABLE llx_auvobankimport_line (
  rowid             integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
  entity            integer DEFAULT 1 NOT NULL,
  fk_account        integer NOT NULL,
  entry_hash        char(64) NOT NULL,
  status            smallint DEFAULT 0 NOT NULL,
  booking_date      date NULL,
  value_date        date NULL,
  amount            double(24,8) NULL,
  currency          varchar(3) NULL,
  counterparty_name varchar(255) NULL,
  counterparty_iban varchar(34) NULL,
  remittance        text NULL,
  info              varchar(255) NULL,
  end_to_end        varchar(64) NULL,
  mandate_id        varchar(64) NULL,
  suggestion        text NULL,
  fk_bank           integer NULL,
  result_type       varchar(32) NULL,
  result_id         integer NULL,
  import_key        varchar(64) NULL,
  date_creation     datetime NOT NULL,
  fk_user_creat     integer NULL,
  date_done         datetime NULL,
  fk_user_done      integer NULL,
  tms               timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=innodb;
