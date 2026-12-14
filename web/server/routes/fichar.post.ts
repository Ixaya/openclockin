import { procesarFichaje } from '../utils/fichaje'

/** POST del formulario de fichaje (web), sin JavaScript de por medio. */
export default defineEventHandler((event) => procesarFichaje(event))
