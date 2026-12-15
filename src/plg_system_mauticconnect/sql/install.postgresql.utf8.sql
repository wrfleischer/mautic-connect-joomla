CREATE TABLE IF NOT EXISTS "#__mauticconnect_store" (
  "store_key" varchar(191) NOT NULL,
  "store_value" text NOT NULL,
  "expires" integer DEFAULT 0 NOT NULL,
  "modified" timestamp without time zone NULL DEFAULT NULL,
  PRIMARY KEY ("store_key")
);
CREATE INDEX IF NOT EXISTS "#__mauticconnect_store_idx_expires" ON "#__mauticconnect_store" ("expires");
