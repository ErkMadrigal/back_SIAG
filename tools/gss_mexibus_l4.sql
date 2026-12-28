-- MEXIBUS Línea 4: liga los 28 servicios de la zona 4 con la sede MEX-SERP-MEXIBUS-004 y con su punto (estación) en Grupo SS.
-- Emparejados por nombre y verificados por coordenadas (diferencia 0 m en todos).
UPDATE servicios s
JOIN (
  SELECT 66 AS id, 'd7ac1788-144d-4b73-97f2-c31e0ffa85a3' AS punto
  UNION ALL SELECT 67 AS id, '8aec9e6b-110a-4daf-891d-dc8ac6ecc958' AS punto
  UNION ALL SELECT 68 AS id, '316efe0b-8319-46ea-a7c9-4836824fc32f' AS punto
  UNION ALL SELECT 69 AS id, 'c28a472b-cadb-438b-9e17-8cd89b7fb79e' AS punto
  UNION ALL SELECT 70 AS id, 'ba78084d-4057-42c5-a1f4-f7704c586ec8' AS punto
  UNION ALL SELECT 71 AS id, 'b50aec18-d274-4809-a945-d66419af3d9f' AS punto
  UNION ALL SELECT 72 AS id, 'a7f07818-6232-46e9-9f89-e245c94e3084' AS punto
  UNION ALL SELECT 73 AS id, 'cb90e4f8-d21f-4b68-b40d-7023843f817d' AS punto
  UNION ALL SELECT 74 AS id, '54aa7808-8e9a-4297-80e1-af54c7d1640c' AS punto
  UNION ALL SELECT 75 AS id, '436d57d8-de5f-4511-bccc-85f66ed98e98' AS punto
  UNION ALL SELECT 76 AS id, '23145598-1a30-423e-9173-a1d621baf0d7' AS punto
  UNION ALL SELECT 77 AS id, '59d744a2-78de-42f3-a5ae-a3fb998bcdd2' AS punto
  UNION ALL SELECT 78 AS id, '3738a719-30a3-45a7-a37e-890f94344b3c' AS punto
  UNION ALL SELECT 79 AS id, '0c6b13b2-7fef-4ec9-99c2-5e6b4b641fc3' AS punto
  UNION ALL SELECT 80 AS id, 'd3833fa9-dc14-4e23-a056-4e64d6cdcccc' AS punto
  UNION ALL SELECT 81 AS id, '11361d16-bc9d-494a-839a-4fc0223f147c' AS punto
  UNION ALL SELECT 82 AS id, 'bf4f37c1-c096-483f-b0e1-b74f3259200d' AS punto
  UNION ALL SELECT 83 AS id, 'e360cc90-58d3-40d4-bbd6-e4ea740a5d46' AS punto
  UNION ALL SELECT 84 AS id, '7cfabfdc-7d3c-4cf4-969e-8cfd34ecdce1' AS punto
  UNION ALL SELECT 85 AS id, '7bdc6875-2edf-48fc-9535-ebcb2e8e8dde' AS punto
  UNION ALL SELECT 86 AS id, 'ecdde625-f6f4-48a8-bbb7-978e033d8302' AS punto
  UNION ALL SELECT 87 AS id, '5c3f0a87-a757-4332-9134-028c238c7f95' AS punto
  UNION ALL SELECT 88 AS id, 'b20e6520-0e3d-4d76-b709-9641005c5ae8' AS punto
  UNION ALL SELECT 89 AS id, '12fc6636-4240-4960-ac87-1dba0acade75' AS punto
  UNION ALL SELECT 90 AS id, 'd7d48fdc-ddd8-4690-a117-9ee318dfc7df' AS punto
  UNION ALL SELECT 91 AS id, '47fbfadf-ee4f-44c7-ab70-cbaee0b91dc1' AS punto
  UNION ALL SELECT 92 AS id, '924af87a-5f96-416b-9def-8003f5a514d7' AS punto
  UNION ALL SELECT 93 AS id, 'ad11c936-5eba-4de3-b060-b2ba52eb3594' AS punto
) m ON m.id = s.id
SET s.gss_site_id  = 'b57820b5-2c7f-4345-8887-45d9e7a19de7',
    s.gss_point_id = m.punto
WHERE s.id_zona = 4;
