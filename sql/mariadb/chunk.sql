CREATE TABLE /*_*/vectorsearch_chunk (
  vsc_page INT UNSIGNED NOT NULL,
  vsc_ordinal INT UNSIGNED NOT NULL,
  vsc_input_hash BINARY(32) NOT NULL,
  vsc_section VARBINARY(1024) NOT NULL,
  vsc_text MEDIUMBLOB NOT NULL,
  vsc_embedding VECTOR(768) NOT NULL,
  PRIMARY KEY (vsc_page, vsc_ordinal),
  KEY vsc_reuse (vsc_page, vsc_input_hash)
) ENGINE=InnoDB;
