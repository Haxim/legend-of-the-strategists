FROM node:24-bookworm-slim AS build
WORKDIR /bot
COPY package*.json ./
RUN npm ci --omit=dev --ignore-scripts
COPY *.mjs ./
RUN npm test

FROM lots-web:dev
COPY --from=build /usr/local/bin/node /usr/local/bin/node
COPY --from=build /bot /bot
WORKDIR /var/www/html
USER www-data
RUN node --version && php -v
CMD ["node", "/bot/bot.mjs"]
