CREATE TABLE /*_*/vectorsearch_page (
  vsp_page INT UNSIGNED NOT NULL,
  vsp_generation BIGINT UNSIGNED NOT NULL,
  vsp_desired_rev INT UNSIGNED NULL,
  vsp_indexed_rev INT UNSIGNED NULL,
  vsp_namespace INT NOT NULL,
  vsp_dbkey VARBINARY(255) NOT NULL,
  PRIMARY KEY (vsp_page)
) ENGINE=InnoDB;
