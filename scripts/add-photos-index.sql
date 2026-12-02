PRAGMA busy_timeout = 5000;
CREATE INDEX IF NOT EXISTS idx_photos_item_ord_id ON photos (item_id, ord, id);
