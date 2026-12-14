DROP TRIGGER IF EXISTS evidence_bundle_verify_hash ON evidence_bundle;
DROP FUNCTION IF EXISTS openclockin_evidence_bundle_before_insert();

DROP TRIGGER IF EXISTS seal_refresh_verify_token ON seal_refresh;
DROP FUNCTION IF EXISTS openclockin_seal_refresh_before_insert();

DROP TRIGGER IF EXISTS seal_verify_token ON seal;
DROP FUNCTION IF EXISTS openclockin_seal_before_insert();

DROP TRIGGER IF EXISTS punch_correction_verify_canonical ON punch_correction;
DROP FUNCTION IF EXISTS openclockin_correction_before_insert();

DROP TRIGGER IF EXISTS punch_verify_canonical ON punch;
DROP FUNCTION IF EXISTS openclockin_punch_before_insert();

DROP TRIGGER IF EXISTS punch_append_only ON punch;
DROP TRIGGER IF EXISTS punch_no_truncate ON punch;
DROP TRIGGER IF EXISTS punch_correction_append_only ON punch_correction;
DROP TRIGGER IF EXISTS punch_correction_no_truncate ON punch_correction;
DROP TRIGGER IF EXISTS seal_append_only ON seal;
DROP TRIGGER IF EXISTS seal_no_truncate ON seal;
DROP TRIGGER IF EXISTS seal_refresh_append_only ON seal_refresh;
DROP TRIGGER IF EXISTS seal_refresh_no_truncate ON seal_refresh;
DROP TRIGGER IF EXISTS evidence_bundle_append_only ON evidence_bundle;
DROP TRIGGER IF EXISTS evidence_bundle_no_truncate ON evidence_bundle;

DROP FUNCTION IF EXISTS openclockin_reject_mutation();
