-- Copyright (C) 2026 auvo-design <r.vogel@auvo-design.de>
-- GPL v3 or later

ALTER TABLE llx_auvobankimport_line ADD UNIQUE INDEX uk_auvobankimport_line_hash (entity, fk_account, entry_hash);
ALTER TABLE llx_auvobankimport_line ADD INDEX idx_auvobankimport_line_status (entity, status);
