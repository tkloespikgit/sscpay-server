import { Agent } from 'node:https';
import { InputError } from './wallet.js';

export type ProxyResolver = (url: string) => Promise<string>;

// Only the origin goes to the system resolver. Never retry a signed operation on a second route.
export async function siteAgent(origin: string, resolveProxy: ProxyResolver, signal: AbortSignal): Promise<Agent | false> {
    signal.throwIfAborted();
    const deadline = AbortSignal.any([signal, AbortSignal.timeout(10_000)]);
    const stopped = Promise.withResolvers<never>();
    const stop = () => stopped.reject(deadline.reason);
    deadline.addEventListener('abort', stop, { once: true });
    try {
        const routes = await Promise.race([resolveProxy(origin + '/'), stopped.promise]);
        signal.throwIfAborted();
        const route = routes.split(';', 1)[0]!.trim();
        if (route === 'DIRECT') return false;
        const match = /^(PROXY|HTTPS) ([a-z0-9._-]+|\[[a-f0-9:]+\]):([1-9]\d{0,4})$/i.exec(route);
        if (!match || Number(match[3]) > 65535) {
            throw new InputError('钱包站点的系统代理配置不受支持。请选择 HTTP 或 HTTPS 代理。');
        }
        const protocol = match[1]!.toUpperCase() === 'HTTPS' ? 'https:' : 'http:';
        const proxy = new URL(protocol + '//' + match[2] + ':' + match[3]);
        return new Agent({ proxyEnv: { HTTPS_PROXY: proxy.href }, keepAlive: false, maxCachedSessions: 0 });
    } catch (error) {
        signal.throwIfAborted();
        if (error instanceof InputError) throw error;
        throw new InputError('无法读取钱包站点的系统代理，请检查代理设置和自动配置脚本。');
    } finally {
        deadline.removeEventListener('abort', stop);
    }
}
