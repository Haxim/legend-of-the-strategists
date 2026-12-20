import {createHmac, timingSafeEqual} from 'node:crypto';
import {createServer} from 'node:http';

const memberPath = /^\/member\/(\d{17,20})$/;

export function hasAssignedRole(guild, roles) {
  return Array.isArray(roles) && roles.some(id =>
    typeof id === 'string' && /^\d{17,20}$/.test(id) && id !== guild);
}

export function patronLookup(guild, secret, fetchRoles) {
  return createServer(async (request, response) => {
    response.setHeader('Cache-Control', 'no-store');
    response.setHeader('Content-Type', 'application/json');
    const write = (status, allowed = false) => {
      response.writeHead(status);
      response.end(JSON.stringify({allowed}));
    };
    const id = request.method === 'GET' && memberPath.exec(request.url)?.[1];
    const signature = request.headers['x-lots-member-check'];
    if (!id || !secret || typeof signature !== 'string' || !/^[0-9a-f]{64}$/.test(signature)) {
      return write(404);
    }
    const expected = createHmac('sha256', secret).update('lots-discord-role:' + id).digest();
    if (!timingSafeEqual(expected, Buffer.from(signature, 'hex'))) return write(404);
    try {
      return write(200, hasAssignedRole(guild, await fetchRoles(id)));
    } catch {
      return write(503);
    }
  });
}
