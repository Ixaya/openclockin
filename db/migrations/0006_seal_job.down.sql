-- Reversión de 0006_seal_job. Sólo se suelta la cola: ni `punch` ni `seal` cambian,
-- porque la cola nunca fue evidencia. Perderla sólo cuesta trabajo de sellado, no
-- constancias ya emitidas.

DROP TABLE seal_job;
