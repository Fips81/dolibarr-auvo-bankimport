-- Copyright (C) 2026 auvo-design <r.vogel@auvo-design.de>
-- GPL v3 or later

ALTER TABLE llx_auvobankimport_rule ADD INDEX idx_auvobankimport_rule_entity (entity, kind);
