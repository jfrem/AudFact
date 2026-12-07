||-- =============================================================
-- Migración: 006_add_semantic_rules_to_AudDisp.sql
-- Tabla: Discolnet.dbo.AudDisp
--
-- Propósito:
--   Desacoplar las reglas/excepciones del juez semántico por
--   cliente, separadas por propósito de producto y de persona:
--     - SemanticProductRules : homologación de artículos/insumos
--     - SemanticPersonRules  : identidad de pacientes/médicos
--
-- Comportamiento y Fallback:
--   - NULL o vacío: aplica únicamente la base global del sistema.
--   - No vacío: se combina con la base global teniendo precedencia
--     sobre restricciones contrarias para ese cliente.
--
-- Idempotencia:
--   Verifica COL_LENGTH antes de alterar la tabla.
--   Verificar/aplicar antes de desplegar el código que lee estas columnas.
-- =============================================================

IF COL_LENGTH('Discolnet.dbo.AudDisp', 'SemanticProductRules') IS NULL
BEGIN
    ALTER TABLE Discolnet.dbo.AudDisp
    ADD SemanticProductRules NVARCHAR(MAX) NULL;

    PRINT 'Columna SemanticProductRules agregada exitosamente a Discolnet.dbo.AudDisp.';
END
ELSE
BEGIN
    PRINT 'La columna SemanticProductRules ya existe en Discolnet.dbo.AudDisp. No se requieren cambios DDL.';
END
GO

IF COL_LENGTH('Discolnet.dbo.AudDisp', 'SemanticPersonRules') IS NULL
BEGIN
    ALTER TABLE Discolnet.dbo.AudDisp
    ADD SemanticPersonRules NVARCHAR(MAX) NULL;

    PRINT 'Columna SemanticPersonRules agregada exitosamente a Discolnet.dbo.AudDisp.';
END
ELSE
BEGIN
    PRINT 'La columna SemanticPersonRules ya existe en Discolnet.dbo.AudDisp. No se requieren cambios DDL.';
END
GO
