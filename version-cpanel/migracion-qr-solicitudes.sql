-- Ejecutar una sola vez en la base existente antes de publicar la función.
CREATE TABLE IF NOT EXISTS cliente_qr (
  dni CHAR(8) NOT NULL,
  medio VARCHAR(8) NOT NULL,
  imagen LONGBLOB NOT NULL,
  imagen_tipo VARCHAR(20) NOT NULL,
  actualizado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (dni, medio)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE solicitudes_prestamo
  ADD COLUMN deposito_medio VARCHAR(8) NULL AFTER diferencia_centimos,
  ADD COLUMN qr_imagen LONGBLOB NULL AFTER deposito_medio,
  ADD COLUMN qr_imagen_tipo VARCHAR(20) NULL AFTER qr_imagen;
