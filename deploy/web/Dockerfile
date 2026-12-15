# syntax=docker/dockerfile:1
#
# `web`: la interfaz Nuxt/Nitro compilada.
#
# Al runtime sólo llega `.output`. `node_modules` de build (cientos de MB), Vite y las
# dependencias de desarrollo se quedan en la primera etapa: la imagen que corre no las lleva.
#
# La dirección del API y la URL del código fuente NO se cuecen aquí: se leen del entorno al
# arrancar (`OPENCLOCKIN_API_PHP`, `NUXT_PUBLIC_SOURCE_URL`), para que quien instala pueda
# cambiar a dónde apunta su copia sin recompilar.

FROM node:22-alpine AS build
WORKDIR /app
# El heap del build no es el del runtime: compilar Nuxt con el techo del runtime no cabe.
ENV NODE_OPTIONS=--max-old-space-size=1024
COPY web/package.json web/package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY web/ ./
RUN npm run build

FROM node:22-alpine AS runtime
WORKDIR /app
ENV NODE_ENV=production \
    HOST=0.0.0.0 \
    PORT=3000 \
    NODE_OPTIONS=--max-old-space-size=192
COPY --from=build /app/.output ./.output
USER node
EXPOSE 3000
CMD ["node", ".output/server/index.mjs"]
