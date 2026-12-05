-- Ejecutar una sola vez antes de publicar los archivos de esta función.
ALTER TABLE comprobantes_yape
  ADD COLUMN tipo_pago VARCHAR(24) NOT NULL DEFAULT 'regular' AFTER estado,
  ADD COLUMN vencimiento_renovar DATE NULL AFTER tipo_pago;
