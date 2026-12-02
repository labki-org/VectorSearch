CREATE TABLE /*_*/vectorsearch_spike (
  id INT UNSIGNED NOT NULL PRIMARY KEY,
  namespace_id INT NOT NULL,
  embedding VECTOR(768) NOT NULL,
  KEY by_namespace (namespace_id),
  VECTOR INDEX cosine_index (embedding) M=8 DISTANCE=cosine
) ENGINE=InnoDB;
