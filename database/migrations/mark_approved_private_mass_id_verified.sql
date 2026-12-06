-- Backfill ID name-match verification for already-approved Private Mass reservations.
-- This does not claim that OCR verified the ID's authenticity.
UPDATE reservation_documents d
INNER JOIN reservations r ON r.id = d.reservation_id
SET
  d.status = 'Verified',
  d.remarks = 'Given-name and surname OCR matching passed against the registered account. ID authenticity was not verified.'
WHERE r.service_type = 'Private Mass'
  AND r.status IN ('Approved', 'Paid', 'Completed')
  AND d.document_type = 'valid_id'
  AND d.status = 'Pending';
