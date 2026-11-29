import { ref, type Ref } from 'vue'
import Echo from 'laravel-echo'
import Pusher from 'pusher-js'
import { requestJson, useSocketId } from '@/http'

/**
 * The one Reverb connection of the page (ADR-0012). Same origin: Caddy forwards /app and /apps to
 * Reverb, so it works on https locally and in production without a second host or port. Channel
 * authorization goes through our own fetch (session + XSRF), like every other write.
 */
export type ConnectionState = 'connecting' | 'connected' | 'unavailable'

export const connectionState: Ref<ConnectionState> = ref('connecting')

let echo: Echo<'reverb'> | null = null

export function realtime(): Echo<'reverb'> | null {
  if (echo || typeof window === 'undefined') return echo
  // The page names the key at runtime (the production image is built without it); the build-time
  // variable stays as the local-development fallback.
  const key =
    document.querySelector<HTMLMetaElement>('meta[name="venttask-reverb-key"]')?.content ||
    (import.meta.env.VITE_REVERB_APP_KEY as string | undefined)
  if (!key) {
    connectionState.value = 'unavailable'
    return null
  }
  ;(window as unknown as { Pusher: typeof Pusher }).Pusher = Pusher
  const tls = window.location.protocol === 'https:'
  const port = Number(window.location.port || (tls ? 443 : 80))
  echo = new Echo({
    broadcaster: 'reverb',
    key,
    wsHost: window.location.hostname,
    wsPort: port,
    wssPort: port,
    forceTLS: tls,
    enabledTransports: ['ws', 'wss'],
    channelAuthorization: {
      endpoint: '/broadcasting/auth',
      transport: 'ajax',
      customHandler: (params: { socketId: string; channelName: string }, callback: (error: Error | null, data: unknown) => void) => {
        requestJson('POST', '/broadcasting/auth', { socket_id: params.socketId, channel_name: params.channelName })
          .then((data) => callback(null, data))
          .catch((error: Error) => callback(error, null))
      },
    },
  } as ConstructorParameters<typeof Echo<'reverb'>>[0])
  useSocketId(socketId)
  const pusher = (echo.connector as unknown as { pusher: Pusher }).pusher
  pusher.connection.bind('state_change', ({ current }: { current: string }) => {
    connectionState.value = current === 'connected' ? 'connected' : current === 'connecting' || current === 'initialized' ? 'connecting' : 'unavailable'
  })
  return echo
}

/** Sent with every write so the server leaves this tab out of its own change's broadcast. */
export function socketId(): string | undefined {
  return echo?.socketId() || undefined
}
