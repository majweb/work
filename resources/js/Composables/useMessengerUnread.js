import { effectScope, onMounted, onUnmounted, ref, watch } from 'vue';
import { usePage } from '@inertiajs/vue3';
import axios from 'axios';
import { playNewMessageSound, primeMessengerSound } from '@/Composables/useMessengerSound';

// Wspólny licznik nieprzeczytanych wiadomości dla wszystkich ikon wiadomości (menu + pływająca).
// Jedno odpytywanie (co 15 s, w karcie w tle co 60 s) i jeden dźwięk, niezależnie od liczby ikon.
const count = ref(0);
let initialized = false;
let users = 0;
let timer = null;
let page = null;

const refresh = async () => {
    try {
        const { data } = await axios.get(route('messages.unread-count'));
        count.value = data.unread_count;
        if (page) page.props.unreadNotifications = data.notifications_count;
    } catch {
        // Sesja wygasła albo brak sieci - spróbujemy przy następnym odpytaniu
    }
};

const schedule = () => {
    clearTimeout(timer);
    timer = setTimeout(async () => {
        await refresh();
        schedule();
    }, document.hidden ? 60000 : 15000);
};

const onVisibility = () => {
    if (!document.hidden) refresh();
    schedule();
};

export function useMessengerUnread() {
    if (!initialized) {
        initialized = true;
        // Odłączony zakres - obserwatory żyją dłużej niż komponent, który je założył (layout montuje się przy każdej nawigacji)
        effectScope(true).run(() => {
            page = usePage();
            count.value = page.props.messengerUnread ?? 0;

            watch(() => page.props.messengerUnread, (value) => {
                if (value !== undefined && value !== null) count.value = value;
            });

            watch(count, (value, previous) => {
                if (value > previous) playNewMessageSound();
            });
        });
    }

    onMounted(() => {
        if (users++ === 0) {
            primeMessengerSound();
            schedule();
            document.addEventListener('visibilitychange', onVisibility);
        }
    });

    onUnmounted(() => {
        if (--users === 0) {
            clearTimeout(timer);
            document.removeEventListener('visibilitychange', onVisibility);
        }
    });

    return { count };
}
