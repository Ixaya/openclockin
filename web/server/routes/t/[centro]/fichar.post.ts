import { procesarFichaje } from '../../../utils/fichaje'

/** El mismo POST, desde el terminal fijo: la marca queda con origen "terminal". */
export default defineEventHandler((event) => procesarFichaje(event))
