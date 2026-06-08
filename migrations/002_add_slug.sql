ALTER TABLE documents ADD COLUMN slug TEXT;
CREATE UNIQUE INDEX documents_slug ON documents (slug);
