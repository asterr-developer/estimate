import { typicalServices } from './catalog-selection.js';
import { computed, createApp, nextTick, ref, watch } from 'vue';
import { createRouter, createWebHistory, useRoute, useRouter } from 'vue-router';
import { render } from './estimate.html?vue-template';
import { render as renderProposalDocument } from './proposal-document.html?vue-template';
import './estimate.css';

const screen = { render: () => null };
const router = createRouter({
    history: createWebHistory(),
    routes: ['/', '/history', '/workspace', '/today', '/integrations', '/telegram-inbox', '/p/:token', '/reset-password/:token'].map(path => ({ path, component: screen })),
});
let csrf = document.querySelector('meta[name="csrf-token"]').content;
const rubles = new Intl.NumberFormat('ru-RU', { style: 'currency', currency: 'RUB', maximumFractionDigits: 2, minimumFractionDigits: 2 });
const formatMoney = cents => rubles.format(cents / 100);
function toCents(value, maximum = 1_000_000_000) {
    const parts = String(value ?? '').trim().replace(/[ \u00a0\u202f]/g, '').match(/^([0-9]{1,12})(?:[,.]([0-9]{1,2}))?$/);
    if (!parts) return null;
    const cents = Number(parts[1]) * 100 + Number((parts[2] ?? '').padEnd(2, '0'));
    return cents <= maximum ? cents : null;
}
const unitPrice = row => row.price_cents ?? toCents(row.price) ?? 0;
const ratio = (amount, numerator, denominator = 100) => Math.floor((amount * numerator + Math.floor(denominator / 2)) / denominator);

async function api(path, data, signal, method = data === undefined ? 'GET' : 'POST') {
    const response = await fetch('/api' + path, {
        method,
        headers: { Accept: 'application/json', ...(data instanceof FormData ? {} : { 'Content-Type': 'application/json' }), 'X-CSRF-TOKEN': csrf },
        body: data === undefined || data instanceof FormData ? data : JSON.stringify(data),
        signal,
        cache: 'no-store',
    });
    if (response.status === 204) return;
    const result = await response.json();
    if (!response.ok) throw Error(result.errors ? Object.values(result.errors)[0][0] : result.message);
    return result;
}

const ProposalDocument = {
    props: ['data', 'number'],
    methods: { formatMoney, unitPrice },
    computed: {
        groups() {
            const groups = (this.data.stages ?? []).map(stage => ({
                ...stage, lines: this.data.lines.filter(line => line.stage === stage.key),
            }));
            const unassigned = this.data.lines.filter(line => !groups.some(stage => stage.key === line.stage));
            if (unassigned.length) groups.push({ key: 'unassigned', name: groups.length ? 'Работы вне этапов' : '', lines: unassigned });
            return groups;
        },
    },
    render: renderProposalDocument,
};

createApp({
    components: { ProposalDocument },
    render,
    setup() {
        const route = useRoute();
        const navigation = useRouter();
        const page = computed(() => route.path);
        const linkedDraft = computed(() => typeof route.query.draft === 'string' ? route.query.draft : null);
        const catalog = ref([]);
        const user = ref(null);
        const sessionReady = ref(false);
        const emptyRecords = () => ({ clients: [], services: [], drafts: [], templates: [], contractors: [], service_sets: [] });
        const records = ref(emptyRecords());
        const telegramInbox = ref([]);
        const telegramReplies = ref({});

        const telegramStatus = ref(null);
        const operations = ref(null);
        const insights = ref(null);
        const insightsPeriod = ref({ from: '', to: '' });
        const insightsError = ref('');
        let insightsRequest = 0;
        async function loadInsights(signal) {
            const request = ++insightsRequest;
            insightsError.value = '';
            const params = new URLSearchParams(Object.entries(insightsPeriod.value).filter(([, value]) => value));
            try {
                const report = await api('/proposal-insights?' + params, undefined, signal);
                if (signal?.aborted || request !== insightsRequest || page.value !== '/today') return;
                insights.value = report;
                insightsPeriod.value = { from: report.from, to: report.to };
            } catch (failure) {
                if (!signal?.aborted && request === insightsRequest && page.value === '/today') {
                    insightsError.value = failure.message;
                    insights.value = null;
                }
            }
        }
        const durationLabel = minutes => minutes === null ? '—' : minutes < 60 ? minutes + ' мин'
            : minutes < 1440 ? Math.floor(minutes / 60) + ' ч ' + minutes % 60 + ' мин'
                : Math.floor(minutes / 1440) + ' д ' + Math.floor(minutes % 1440 / 60) + ' ч';

        const batchDialog = ref(null);
        const batchFile = ref(null);
        const batchPreview = ref(null);
        const batchStages = ref({});

        const batchResult = ref(null);
        function downloadBankExceptions() {
            const rows = batchPreview.value.rows.filter(entry => entry.status !== 'ready');
            const labels = { invalid: 'Проверьте поля', duplicate: 'Повтор или уже учтено',
                missing_invoice: 'Не указан счёт', other_invoice: 'Счёт недоступен', needs_review: 'Нужна сверка' };
            const cell = value => {
                let text = String(value ?? '');
                if (/^[\s\u200B-\u200F\u202A-\u202E\u2060-\u206F]*[=+\-@]|^[\t\r\n]/u.test(text)) text = "'" + text;
                return '"' + text.replaceAll('"', '""') + '"';
            };
            const data = [['Строка', 'Операция', 'Дата', 'Сумма, ₽', 'Счёт', 'Причина'],
                ...rows.map(entry => [entry.line, entry.id, entry.date, entry.amount == null ? '' :
                    (entry.amount / 100).toFixed(2).replace('.', ','), entry.invoice, labels[entry.status] ?? entry.status])];
            const url = URL.createObjectURL(new Blob(['\uFEFF', data.map(row => row.map(cell).join(';')).join('\r\n')],
                { type: 'text/csv;charset=utf-8' }));
            const link = document.createElement('a');
            link.href = url;
            link.download = 'bank-exceptions.csv';
            link.click();
            setTimeout(() => URL.revokeObjectURL(url), 1000);
        }
        function openBankBatch() {
            setBatchFile(null);
            batchDialog.value.showModal();
            const fileInput = batchDialog.value.querySelector('input[type=file]');
            if (fileInput) fileInput.value = '';
        }
        function setBatchFile(file) {
            batchFile.value = file ?? null;
            batchPreview.value = null;
            batchStages.value = {};
            batchResult.value = null;
        }
        function inspectBankBatch() {
            return send(async () => {
                const form = new FormData();
                form.append('file', batchFile.value);
                batchPreview.value = await api('/bank-receipts/inspect', form);
                batchStages.value = {};
            });
        }
        function applyBankBatch() {
            return send(async () => {
                const selection = Object.entries(batchStages.value).filter(([, index]) => index !== '')
                    .map(([line, payment_index]) => ({ line: Number(line), payment_index: Number(payment_index) }));
                const form = new FormData();
                form.append('file', batchFile.value);
                form.append('checksum', batchPreview.value.checksum);
                form.append('selection', JSON.stringify(selection));
                const result = await api('/bank-receipts/apply', form);
                const refreshed = new FormData();
                refreshed.append('file', batchFile.value);
                batchPreview.value = await api('/bank-receipts/inspect', refreshed);
                batchResult.value = result.recorded;
                batchStages.value = {};
            });
        }
        const paymentExceptions = ref(null);
        const paymentExceptionReasons = {
            provider_mismatch: 'Данные ЮKassa отличаются от ожидаемых',
            stale_proposal: 'Редакция больше недоступна для оплаты',
            changed_balance: 'Остаток по этапу изменился',
        };
        async function loadPaymentExceptions(pageNumber = 1, signal) {
            paymentExceptions.value = await api('/payment-exceptions?page=' + pageNumber, undefined, signal);
        }

        function changePaymentExceptionPage(pageNumber) {
            return send(() => loadPaymentExceptions(pageNumber));
        }

        function recheckPaymentException(attempt) {
            return send(async () => {
                await api('/proposals/' + attempt.token + '/provider-payments/' + attempt.id + '/sync', {});
                await loadPaymentExceptions(paymentExceptions.value.page);
                if (!paymentExceptions.value.items.length && paymentExceptions.value.page > 1) {
                    await loadPaymentExceptions(paymentExceptions.value.page - 1);
                }
            });
        }
        const paymentReturn = ref(null);
        const deliveryLabels = {
            queued: 'В очереди', logged: 'В тестовом журнале', sent: 'Передано сервису доставки',
            failed: 'Сбой', sending: 'Отправляется', unknown: 'Доставка не подтверждена', claimed: 'Обрабатывается', cancelled: 'Отменено',
        };
        function refreshOperations() {
            return send(async () => { operations.value = await api('/estimate-operations'); });
        }

        async function followPaymentReturn(endpoint, attempt, signal) {
            const path = endpoint + '/provider-payments/' + encodeURIComponent(attempt);
            paymentReturn.value = 'pending';
            for (let check = 0; check < 5 && !signal.aborted; check++) {
                try {
                    const result = await api(path, undefined, signal);
                    if (signal.aborted) return;
                    paymentReturn.value = result.status;
                    if (!['creating', 'pending'].includes(result.status)) return;
                } catch {
                    if (!signal.aborted) paymentReturn.value = 'unavailable';
                    return;
                }
                if (check < 4) await new Promise(resolve => setTimeout(resolve, 3000));
            }
        }
        const exchange = ref({ telegram: {} });
        async function trackExchange(key, operation, signal) {
            exchange.value[key] = { ...exchange.value[key], busy: true };
            try {
                const result = await operation();
                if (!signal?.aborted) exchange.value[key] = { lastSuccess: new Date().toISOString() };
                return result;
            } catch (failure) {
                if (!signal?.aborted) exchange.value[key] = { ...exchange.value[key], busy: false, error: failure.message };
                throw failure;
            }
        }

        async function loadTelegramInbox(signal) {
            telegramInbox.value = await trackExchange('telegram', () => api('/telegram/inbox', undefined, signal), signal);
        }

        async function checkTelegram() {
            await send(async () => {
                await loadTelegramInbox();
                telegramStatus.value = await api('/telegram/status');
            });
        }

        function replyTelegram(item) {
            return send(async () => {
                const form = telegramReplies.value[item.id] ?? {};
                delete telegramFeedback.value[item.id];
                await api('/telegram/inbox/' + item.id + '/reply', form);
                telegramReplies.value[item.id] = { comment: '', proposal_id: '' };
                await loadTelegramInbox();
                telegramFeedback.value[item.id] = 'Ответ сохранён в обращении.';
            });
        }
        const draftId = ref(null);
        const draftVersion = ref(null);
        const accountForm = ref({ name: '', email: '', password: '' });
        const register = ref(false);
        const forgot = ref(false);
        const resetForm = ref({ email: String(route.query.email ?? ''), password: '', password_confirmation: '' });
        const templateName = ref('');
        const templateDialog = ref(null);
        const serviceSetDialog = ref(null);
        const serviceSetName = ref('');
        const serviceSetSelection = ref([]);
        function openServiceSets() {
            serviceSetSelection.value = draft.value.lines.filter(item => item.name.trim()).map(item => item.id);
            serviceSetDialog.value.showModal();
        }
        function saveServiceSet() {
            return send(async () => {
                const lines = draft.value.lines.filter(item => serviceSetSelection.value.includes(item.id))
                    .map(({ name, quantity, unit, price, cost, optional }) => ({ name, quantity, unit, price, cost, optional: Boolean(optional) }));
                const row = await api('/workspace/service_sets', { name: serviceSetName.value, lines });
                records.value.service_sets.unshift(row);
                serviceSetName.value = '';
                notice.value = 'Набор услуг сохранён.';
            });
        }
        function applyServiceSet(item) {
            const [first] = draft.value.lines;
            const empty = draft.value.lines.length === 1 && !first.name.trim() && !toCents(first.price) && !first.cost
                && Number(first.quantity) === 1 && first.unit === 'шт.' && !first.stage && !first.optional;
            const rows = empty ? [] : draft.value.lines;
            if (rows.length + item.data.lines.length > 30) {
                error.value = 'В смете может быть до 30 позиций.';
                return;
            }
            draft.value.lines = [...rows, ...item.data.lines.map(data => ({ ...line(data.name, data.price), ...data }))];
            serviceSetDialog.value.close();
        }
        const activeClient = ref(null);
        const clientCard = computed(() => records.value.clients.find(row => row.id === activeClient.value));
        const clientProposals = computed(() => history.value.filter(row => row.client_record_id === activeClient.value));
        const clientDrafts = computed(() => records.value.drafts.filter(row => row.data.client_record_id === activeClient.value));
        const changeComment = ref('');
        const lineComments = ref({});
        const archiveView = ref(false);
        const receiptsDialog = ref(null);
        const emailDialog = ref(null);
        const emailRecipient = ref('');
        const emailItem = ref(null);
        let proposalEmailRequest = null;
        const checkoutInputs = ref({});
        function openProposalEmail(item) {
            emailItem.value = item;
            emailRecipient.value = '';
            proposalEmailRequest = null;
            emailDialog.value.showModal();
        }
        function sendProposalEmail() {
            return send(async () => {
                if (proposalEmailRequest?.email !== emailRecipient.value) {
                    proposalEmailRequest = { email: emailRecipient.value, request_id: crypto.randomUUID() };
                }
                const result = await api('/proposals/' + emailItem.value.token + '/email', proposalEmailRequest);
                emailItem.value.email_status = result.status;
                emailItem.value.contact_task = null;
                emailDialog.value.close();
                notice.value = deliveryLabels[result.status] ?? 'Статус отправки доступен в карточке предложения.';
            });
        }
        function saveCheckoutLink(index, payment) {
            return send(async () => {
                const url = checkoutInputs.value[index]?.trim() || null;
                const endpoint = '/proposals/' + receiptItem.value.token;
                await api(endpoint + '/payment-links/' + index, { url, remaining: payment.remaining });
                refreshReceiptData(await api(endpoint + '/receipts'));
            });
        }
        const receiptItem = ref(null);
        const receiptData = ref(null);
        const invoiceRequests = new Map();

        const invoiceShare = ref(null);
        const invoiceEmail = ref(null);
        function openInvoiceEmail(invoice, kind) {
            invoiceEmail.value = { id: invoice.id, number: invoice.number, kind, email: '', request_id: crypto.randomUUID() };
        }
        function refreshInvoiceStatuses() {
            return send(async () => {
                refreshReceiptData(await api('/proposals/' + receiptItem.value.token + '/receipts'), false);
            });
        }
        function sendInvoiceEmail() {
            return send(async () => {
                const { id, kind, email, request_id } = invoiceEmail.value;
                const endpoint = '/proposals/' + receiptItem.value.token;
                const result = await api(endpoint + '/invoices/' + id + '/email', { kind, email, request_id });
                invoiceEmail.value = null;
                notice.value = deliveryLabels[result.status] ?? 'Статус отправки доступен в карточке счёта.';
                refreshReceiptData(await api(endpoint + '/receipts'), false);
            });
        }
        async function copyInvoiceLink() {
            try {
                await navigator.clipboard.writeText(invoiceShare.value.url);
                invoiceShare.value.copied = true;
            } catch {
                const input = receiptsDialog.value.querySelector('[data-invoice-share]');
                input?.focus();
                input?.select();
            }
        }
        function shareInvoice(invoice) {
            if (invoice.manual_shared_at && !window.confirm('Обновить ссылку для копирования? Предыдущая скопированная ссылка перестанет открываться.')) return;
            return send(async () => {
                const endpoint = '/proposals/' + receiptItem.value.token;
                const result = await api(endpoint + '/invoices/' + invoice.id + '/share', {});
                invoiceShare.value = { id: invoice.id, url: new URL(result.url, location.origin).href, copied: false, expires_at: result.expires_at };
                invoice.manual_shared_at = invoice.shared_at = new Date().toISOString();
            });
        }
        function revokeInvoiceShare(invoice) {
            if (!window.confirm('Отозвать все ссылки на счёт ' + invoice.number + ', включая ссылки из писем?')) return;
            return send(async () => {
                await api('/proposals/' + receiptItem.value.token + '/invoices/' + invoice.id + '/share', undefined, undefined, 'DELETE');
                invoice.manual_shared_at = invoice.shared_at = null;
                if (invoiceShare.value?.id === invoice.id) invoiceShare.value = null;
            });
        }
        const bankFile = ref(null);
        const bankFileGeneration = ref(0);
        const bankPreview = ref(null);
        const bankStages = ref({});
        const bankLabels = { ready: 'Доступно для импорта', invalid: 'Проверьте поля', duplicate: 'Повтор операции', other_invoice: 'Другой или отменённый счёт' };
        function resetBankFile(file = null) {
            bankFile.value = file;
            if (!file) bankFileGeneration.value++;
            bankPreview.value = null;
            bankStages.value = {};
        }
        function inspectBankReceipts() {
            return send(async () => {
                const form = new FormData();
                form.append('file', bankFile.value);
                bankPreview.value = await api('/proposals/' + receiptItem.value.token + '/bank-receipts/inspect', form);
                bankStages.value = {};
            });
        }
        function applyBankReceipts() {
            return send(async () => {
                const selection = Object.entries(bankStages.value).filter(([, index]) => index !== '')
                    .map(([line, payment_index]) => ({ line: Number(line), payment_index: Number(payment_index) }));
                const form = new FormData();
                form.append('file', bankFile.value);
                form.append('checksum', bankPreview.value.checksum);
                form.append('selection', JSON.stringify(selection));
                refreshReceiptData(await api('/proposals/' + receiptItem.value.token + '/bank-receipts/apply', form));
                resetBankFile();
                notice.value = 'Поступления из выписки сохранены.';
            });
        }
        function issueInvoice() {
            return send(async () => {
                const item = receiptItem.value;
                const remaining = receiptData.value.summary.remaining;
                const key = item.id + ':' + remaining;
                const requestId = invoiceRequests.get(key) ?? crypto.randomUUID();
                invoiceRequests.set(key, requestId);
                refreshReceiptData(await api('/proposals/' + item.token + '/invoices', { request_id: requestId, remaining }));
                invoiceRequests.delete(key);
            });
        }
        function cancelInvoice(invoice) {
            if (!window.confirm('Отменить счёт ' + invoice.number + '? Файл останется в истории.')) return;
            return send(async () => {
                refreshReceiptData(await api('/proposals/' + receiptItem.value.token + '/invoices/' + invoice.id + '/cancel', {}));
                if (invoiceShare.value?.id === invoice.id) invoiceShare.value = null;
            });
        }
        const allocationInputs = ref([]);
        const providerRequests = new Map();
        function createProviderPayment(index, payment) {
            return send(async () => {
                const key = receiptItem.value.id + ':' + index + ':' + payment.remaining;
                const requestId = providerRequests.get(key) ?? crypto.randomUUID();
                providerRequests.set(key, requestId);
                const result = await api('/proposals/' + receiptItem.value.token + '/provider-payments/' + index, {
                    request_id: requestId, remaining: payment.remaining,
                });
                providerRequests.delete(key);
                refreshReceiptData(result);
            });
        }
        function syncProviderPayment(item) {
            return send(async () => {
                refreshReceiptData(await api('/proposals/' + receiptItem.value.token + '/provider-payments/' + item.id + '/sync', {}));
            });
        }
        const includeCompletedContacts = ref(false);
        function updateContactTask(item, state) {
            return send(async () => {
                const result = await api('/proposals/' + item.token + '/contact-task', { state });
                item.contact_task = result.contact_task;
            });
        }
        function saveReconciliation(cancel = false) {
            return send(async () => {
                const allocations = cancel ? [] : allocationInputs.value.map(value => value === '' ? 0 : toCents(value, 40_000_000_000_000));
                if (allocations.some(value => value === null)) throw Error('Укажите суммы в рублях и копейках.');
                refreshReceiptData(await api('/proposals/' + receiptItem.value.token + '/reconciliation', {
                    allocations, request_id: crypto.randomUUID(),
                }));
            });
        }
        const receiptInput = ref({});
        const moscowDay = new Intl.DateTimeFormat('en-CA', { timeZone: 'Europe/Moscow', year: 'numeric', month: '2-digit', day: '2-digit' });
        const draftUpdatedDay = value => {
            if (!value) return null;
            const date = new Date(value.replace(' ', 'T').replace(/^(\d{4}-\d{2}-\d{2}T[\d:.]+)$/, '$1Z'));
            return Number.isNaN(date.getTime()) ? null : moscowDay.format(date);
        };
        const emptyTasks = () => ({ changes: [], expiring: [], stale: [], overdue: [], contacts: [] });
        const taskFeed = ref(emptyTasks());
        const taskCounts = ref({ changes: 0, expiring: 0, stale: 0, overdue: 0 });
        const taskCount = computed(() => Object.values(taskCounts.value).reduce((total, count) => total + count, 0));
        let taskRequest = 0;
        async function loadTasks(countsOnly, signal) {
            const request = ++taskRequest;
            const data = await api('/proposal-tasks' + (countsOnly ? '?counts=1' : ''), undefined, signal);
            if (request !== taskRequest || signal?.aborted || page.value !== (countsOnly ? '/' : '/today')) return;
            if (countsOnly) taskCounts.value = data;
            else taskFeed.value = data;
        }
        function refreshTaskFeed() {
            if (page.value === '/' || page.value === '/today') void loadTasks(page.value === '/').catch(() => {});
        }
        const followUps = computed(() => ({
            ...taskFeed.value,
            contacts: user.value ? taskFeed.value.contacts.filter(item => {
                const task = item.contact_task;
                const deferred = task?.state === 'snoozed' && new Date(task.until.replace(' ', 'T') + 'Z') > new Date();
                return !['queued', 'sending'].includes(item.email_status)
                    && (includeCompletedContacts.value || (task?.state !== 'done' && !deferred));
            }) : [],
        }));
        const todaySections = computed(() => [
            ['changes', 'Запрошены правки'],
            ['overdue', 'Просроченные платежи'],
            ['expiring', 'Истекают за 3 дня'],
            ['contacts', 'Связаться с клиентом'],
            ['stale', 'Черновики без правок 7+ дней'],
        ].sort(([first], [second]) =>
            Number(Boolean(followUps.value[second].length)) - Number(Boolean(followUps.value[first].length))));
        const draftUpdatedLabel = value => draftUpdatedDay(value)?.split('-').reverse().join('.');

        const accountDialog = ref(null);
        const reviewDialog = ref(null);
        const review = ref(null);
        const reviewError = ref('');
        const editing = ref({});
        const notice = ref('');
        const history = ref([]);
        const shared = ref(null);
        const issued = ref(null);
        const clientName = ref('');
        const clientVariant = ref('');
        const reviewVariant = ref('expanded');
        const pending = ref(false);
        const loading = ref(false);
        const error = ref('');
        const copied = ref(false);
        const shareField = ref(null);
        const query = ref('');
        const statusFilter = ref('all');
        const statusLabels = { pending: 'Ожидают ответа', changes: 'Запрошены правки', accepted: 'Приняты', expired: 'Просрочены', withdrawn: 'Отозваны' };
        const statusNames = { pending: 'Ожидает ответа', changes: 'Запрошены правки', accepted: 'Принято', expired: 'Срок истёк', withdrawn: 'Отозвано' };
        const draftSaved = ref(false);
        const savedDraftSnapshot = ref(null);
        const savingDraft = ref(false);
        const previewActualSize = ref(false);
        const recordFeedback = ref({});
        const telegramFeedback = ref({});
        const importDialog = ref(null);
        const importResult = ref(null);
        let nextId = 1;
        const line = (name = '', price = 0) => ({ id: nextId++, name, price, cost: '', quantity: 1, unit: 'шт.' });
        const terms = { basis: '', price_type: 'fixed', valid_until: '', sender_details: '', sender_contact: '', client_details: '', starts_on: '', ends_on: '', advance_percent: 0, change_type: 'original', client_record_id: null, vat_mode: 'none', vat_rate: '' };
        const draft = ref({
            ...terms,
            stages: [], payments: [],
            title: 'Разработка сайта',
            sender: 'Студия «Контур»',
            client: 'Компания «Север»',
            lines: [line('Аудит и прототип', 18000), line('Дизайн интерфейса', 25500), line('Адаптивная вёрстка', 16000)],
            discount: 5,
            notes: 'Срок выполнения - 15 рабочих дней после согласования. Оплата в два этапа.',
        });
        const draftKey = 'estimate:draft:v1';
        try {
            const saved = JSON.parse(localStorage.getItem(draftKey));
            if (saved && Array.isArray(saved.lines) && saved.lines.length > 0 && saved.lines.length <= 30) {
                draft.value = { ...terms, stages: [], payments: [], ...saved, lines: saved.lines.map(row => ({ unit: 'усл.', ...row, id: nextId++ })) };
                draftSaved.value = true;
            }
        } catch {}
        watch(draft, value => {
            if (user.value) { draftSaved.value = false; return; }
            try {
                localStorage.setItem(draftKey, JSON.stringify(value));
                draftSaved.value = true;
            } catch { draftSaved.value = false; }
        }, { deep: true });

        const blankDraft = () => ({ ...terms, stages: [], payments: [], title: '', sender: '', client: '', discount: 0, notes: '', lines: [line()] });
        const payload = () => {
            const { lines, stages, payments, ...fields } = draft.value;
            return { ...fields, payments: payments.map(({ label, percent, due_on }) => ({ label, percent, due_on })),
                stages: stages.map(({ key, name, due_on }) => ({ key, name, due_on })),
                lines: lines.map(({ name, quantity, price, unit, stage, cost, optional }) => ({ name, quantity, price, unit, stage, ...(optional ? { optional: true } : {}), ...(user.value && cost != null && cost !== '' ? { cost } : {}) })) };
        };

        async function loadWorkspace() {
            const kinds = Object.keys(emptyRecords());
            const lists = await Promise.all(kinds.map(kind => api('/workspace/' + kind)));
            records.value = Object.fromEntries(kinds.map((kind, index) => [kind, lists[index]]));
        }

        function openLinkedDraft() {
            const id = linkedDraft.value;
            const item = records.value.drafts.find(row => String(row.id) === id);
            if (item) {
                openDraft(item);
                if (!draft.value.sender && records.value.contractors[0]) selectContractor(records.value.contractors[0].id);
            }
        }

        const session = api('/session').then(result => {
            user.value = result.user;
            csrf = result.token;
            if (user.value) {
                draft.value = blankDraft();
                return loadWorkspace().then(() => {
                    const profile = records.value.contractors[0];
                    if (profile && !draft.value.sender) selectContractor(profile.id);
                    openLinkedDraft();
                });
            }
        }).catch(failure => { error.value = failure.message; }).finally(() => { sessionReady.value = true; });

        async function authenticate() {
            await send(async () => {
                if (forgot.value) {
                    notice.value = (await api('/session/forgot', { email: accountForm.value.email })).message;
                    accountDialog.value.close();
                    forgot.value = false;
                    return;
                }
                const result = await api('/session/' + (register.value ? 'register' : 'login'), accountForm.value);
                user.value = result.user;
                csrf = result.token;
                accountForm.value = { name: '', email: '', password: '' };
                register.value = false;
                forgot.value = false;
                draftId.value = null;
                issued.value = null;
                accountDialog.value.close();
                await loadWorkspace();
                openLinkedDraft();
                if (page.value === '/history') await loadProposalList();
                if (['/workspace', '/telegram-inbox'].includes(page.value)) history.value = await api('/proposals');
                if (page.value === '/today' || page.value === '/') await loadTasks(page.value === '/');
                if (page.value === '/telegram-inbox') await loadTelegramInbox();
            });
        }

        function resetPassword() {
            return send(async () => {
                const result = await api('/session/reset', { ...resetForm.value, token: route.params.token });
                csrf = result.token;
                user.value = null;
                records.value = emptyRecords();
                accountForm.value.email = resetForm.value.email;
                resetForm.value.password = resetForm.value.password_confirmation = '';
                await navigation.push('/workspace');
                notice.value = result.message;
                accountDialog.value.showModal();
            });
        }

        function signOut() {
            return send(async () => {
                csrf = (await api('/session/logout', {})).token;
                user.value = null;
                records.value = emptyRecords();
                history.value = [];
                taskRequest++;
                taskFeed.value = emptyTasks();
                taskCounts.value = { changes: 0, expiring: 0, stale: 0, overdue: 0 };
                refreshTaskFeed();
                listRequest?.abort();
                proposalList.value = { items: [], has_next: false };
                proposalDetails.value = {};
                projectCards.value = {};
                telegramInbox.value = [];
                exchange.value = { telegram: {} };
                telegramStatus.value = null;
                telegramReplies.value = {};
                editing.value = {};
                activeClient.value = null;
                draftId.value = null;
                issued.value = null;
                review.value = null;
                draft.value = blankDraft();
                await navigation.push('/');
            });
        }

        function closeActionMenu(disclosure) {
            disclosure.open = false;
            if (disclosure.contains(document.activeElement)) disclosure.querySelector('summary').focus();
        }

        const draftSnapshot = computed(() => JSON.stringify(draft.value));
        const draftStatus = computed(() => {
            if (savingDraft.value) return 'Сохраняем…';
            if (!user.value && draftSaved.value) return 'Сохранено в браузере';
            if (draftId.value && savedDraftSnapshot.value === draftSnapshot.value) return 'Сохранено';
            return 'Есть несохранённые изменения';
        });

        function saveDraft() {
            return send(async () => {
                const snapshot = draftSnapshot.value;
                savingDraft.value = true;
                try {
                    const row = await api('/workspace/drafts' + (draftId.value ? '/' + draftId.value : ''), {
                        ...payload(), version: draftVersion.value,
                    });
                    draftId.value = row.id;
                    draftVersion.value = row.version;
                    records.value.drafts = [row, ...records.value.drafts.filter(item => item.id !== row.id)];
                    savedDraftSnapshot.value = snapshot;
                    refreshTaskFeed();
                } finally {
                    savingDraft.value = false;
                }
            });
        }

        function openTaskDraft(item) {
            return send(async () => openDraft(await api('/workspace/drafts/' + item.id)));
        }

        function openDraft(item) {
            draft.value = { ...terms, stages: [], payments: [], ...item.data,
                payments: (item.data.payments ?? []).map(row => ({ ...row, id: nextId++ })),
                lines: item.data.lines.map(row => ({ ...row, id: nextId++ })) };
            draftId.value = item.id;
            draftVersion.value = item.version;
            savedDraftSnapshot.value = draftSnapshot.value;
            issued.value = null;
            navigation.push('/');
        }

        function selectClient(id) {
            const row = records.value.clients.find(item => String(item.id) === id);
            if (!row) return;
            draft.value.client = row.data.name;
            draft.value.client_details = row.data.details ?? '';
            draft.value.client_record_id = row.id;
        }

        function selectContractor(id) {
            const row = records.value.contractors.find(item => String(item.id) === String(id));
            if (!row) return;
            Object.assign(draft.value, { sender: row.data.name, sender_details: row.data.details ?? '', sender_contact: row.data.contact ?? '' });
        }

        async function openClientCard(item) {
            activeClient.value = item.id;
            await nextTick();
            document.querySelector('.client-card')?.scrollIntoView({ block: 'start' });
        }

        function saveTemplate() {
            return send(async () => {
                const data = { ...payload(), template_name: templateName.value };
                const row = await api('/workspace/templates', data);
                records.value.templates.unshift(row);
                templateName.value = '';
                templateDialog.value.close();
                notice.value = 'Шаблон сохранён.';
            });
        }

        function useTemplate(item) {
            if (!window.confirm('Заменить текущий черновик содержимым шаблона?')) return;
            const { template_name, ...data } = item.data;
            const start = data.starts_on || data.stages?.map(stage => stage.due_on).filter(Boolean).sort()[0];
            const now = Date.parse(moscowDay.format(new Date()) + 'T00:00:00Z');
            const offset = start ? now - Date.parse(start + 'T00:00:00Z') : 0;
            const move = date => date ? new Date(Date.parse(date + 'T00:00:00Z') + offset).toISOString().slice(0, 10) : '';
            openDraft({ id: null, version: null, data: { ...data,
                starts_on: move(data.starts_on), ends_on: move(data.ends_on),
                stages: (data.stages ?? []).map(stage => ({ ...stage, due_on: move(stage.due_on) })),
                client: '', client_details: '', client_record_id: null, valid_until: '',
            } });
        }

        function addStage() {
            if (draft.value.stages.length < 10) draft.value.stages.push({ key: crypto.randomUUID?.() ?? 'stage-' + Date.now() + '-' + nextId++, name: '', due_on: '' });
        }
        function removeStage(stage) {
            draft.value.stages = draft.value.stages.filter(item => item.key !== stage.key);
            for (const position of draft.value.lines) {
                if (position.stage === stage.key) position.stage = null;
            }
        }
        function moveStage(index, step) {
            const next = index + step;
            const stages = draft.value.stages;
            if (next < 0 || next >= stages.length) return;
            [stages[index], stages[next]] = [stages[next], stages[index]];
        }

        function saveRecord(kind, form) {
            return send(async () => {
                delete recordFeedback.value[kind];
                const row = await api('/workspace/' + kind + (form.id ? '/' + form.id : ''), form);
                records.value[kind] = [row, ...records.value[kind].filter(item => item.id !== row.id)];
                delete editing.value[kind];
                recordFeedback.value[kind] = 'Запись сохранена.';
            });
        }

        function removeRecord(kind, item) {
            if (!window.confirm('Удалить эту запись?')) return;
            return send(async () => {
                await api('/workspace/' + kind + '/' + item.id, undefined, undefined, 'DELETE');
                records.value[kind] = records.value[kind].filter(row => row.id !== item.id);
                if (kind === 'drafts' && draftId.value === item.id) draftId.value = null;
                if (editing.value[kind]?.id === item.id) delete editing.value[kind];
                notice.value = 'Запись удалена.';
            });
        }

        const preview = computed(() => {
            const lines = draft.value.lines.map(row => ({
                ...row,
                amount: Math.max(0, Math.min(999, Math.trunc(Number(row.quantity) || 0))) * unitPrice(row),
            }));
            const subtotal = lines.reduce((sum, row) => sum + row.amount, 0);
            const percentValue = value => Math.max(0, Math.min(100, Math.trunc(Number(value) || 0)));
            const discount_amount = ratio(subtotal, percentValue(draft.value.discount));
            const discounted = subtotal - discount_amount;
            const rate = draft.value.vat_mode === 'none' ? 0 : percentValue(draft.value.vat_rate);
            const vat_amount = ratio(discounted, rate, draft.value.vat_mode === 'included' ? 100 + rate : 100);
            const vat_base = draft.value.vat_mode === 'included' ? discounted - vat_amount : discounted;
            const total = vat_base + vat_amount;
            const advance = ratio(total, percentValue(draft.value.advance_percent));
            let share = 0, paid = 0;
            const payments = draft.value.payments.map(payment => {
                share += percentValue(payment.percent);
                const cumulative = ratio(total, Math.min(100, share));
                const amount = cumulative - paid;
                paid = cumulative;
                return { ...payment, amount };
            });
            const stages = draft.value.stages.map(stage => ({ ...stage,
                subtotal: lines.filter(row => row.stage === stage.key).reduce((sum, row) => sum + row.amount, 0),
            }));
            const costs = draft.value.lines.map(row => toCents(row.cost));
            const costKnown = user.value && costs.every(value => value !== null);
            const costTotal = costKnown ? draft.value.lines.reduce((sum, row, index) => sum + costs[index] * Math.max(1, Math.trunc(Number(row.quantity) || 1)), 0) : 0;
            return { ...draft.value, stages, lines, subtotal, discount_amount, vat_amount, vat_base,
                total, advance, balance: total - advance, payments, share, costKnown, profit: vat_base - costTotal,
                marginPercent: vat_base ? Math.round((vat_base - costTotal) * 10000 / vat_base) / 100 : 0 };
        });
        const shareUrl = computed(() => issued.value && new URL('/p/' + issued.value.token, location.origin).href);
        const proposalNumber = id => 'КП-' + String(id).padStart(4, '0');
        const proposalList = ref({ items: [], has_next: false });
        const proposalPage = ref(1);
        const proposalDetails = ref({});
        const projectCards = ref({});
        let listRequest;
        let searchTimer;

        async function loadProposalList(number = 1) {
            listRequest?.abort();
            const controller = listRequest = new AbortController();
            loading.value = true;
            error.value = '';
            try {
                const params = new URLSearchParams({ page: number, archived: Number(archiveView.value), status: statusFilter.value, q: query.value.trim() });
                const result = await api('/proposal-list?' + params, undefined, controller.signal);
                if (!controller.signal.aborted) {
                    if (!result.items.length && number > 1) return loadProposalList(number - 1);
                    proposalList.value = result;
                    proposalPage.value = number;
                }
            } catch (failure) {
                if (!controller.signal.aborted) error.value = failure.message;
            } finally {
                if (!controller.signal.aborted) loading.value = false;
            }
        }

        watch([archiveView, statusFilter, query], () => {
            clearTimeout(searchTimer);
            listRequest?.abort();
            if (page.value === '/history') searchTimer = setTimeout(() => loadProposalList(), 200);
        });

        async function loadProposalDetails(item) {
            await send(async () => {
                const details = await api('/proposal-list/' + item.token);
                proposalDetails.value[item.id] = details;
            });
        }
        async function loadProjectCard(item) {
            await send(async () => {
                projectCards.value[item.id] = await api('/projects/' + item.token);
            });
        }
        const versions = computed(() => new Map(history.value.map(item => [item.id, item])));
        function changes(item, previousItem = versions.value.get(item.revision_of)) {
            const previous = previousItem?.snapshot;
            if (!previous) return [];
            const current = item.snapshot;
            const descriptions = [];
            const sample = (row, doc) => row ? [row.name, row.quantity + ' ' + (row.unit || 'ед.'), formatMoney(unitPrice(row)),
                doc.stages?.find(stage => stage.key === row.stage)?.name].filter(Boolean).join(' · ') : 'Нет позиции';
            for (let index = 0; index < Math.max(previous.lines.length, current.lines.length); index++) {
                const before = sample(previous.lines[index], previous);
                const after = sample(current.lines[index], current);
                if (before !== after) descriptions.push({ label: 'Позиция ' + (index + 1), before, after });
            }
            const stageText = stage => stage ? [stage.name, stage.due_on?.split('-').reverse().join('.')].filter(Boolean).join(' · ') : 'Нет этапа';
            const beforeStages = previous.stages ?? [], afterStages = current.stages ?? [];
            for (let index = 0; index < Math.max(beforeStages.length, afterStages.length); index++) {
                const before = stageText(beforeStages[index]), after = stageText(afterStages[index]);
                if (before !== after) descriptions.push({ label: 'Этап ' + (index + 1), before, after });
            }
            const paymentText = payment => payment ? [payment.label, payment.percent + '%',
                payment.due_on?.split('-').reverse().join('.'), payment.amount != null ? formatMoney(payment.amount) : null]
                .filter(Boolean).join(' · ') : 'нет платежа';
            const beforePayments = previous.payments ?? [], afterPayments = current.payments ?? [];
            for (let index = 0; index < Math.max(beforePayments.length, afterPayments.length); index++) {
                const before = paymentText(beforePayments[index]), after = paymentText(afterPayments[index]);
                if (before !== after) descriptions.push({ label: 'Платёж ' + (index + 1), before, after });
            }
            for (const [key, label] of Object.entries({
                title: 'Проект', sender: 'Подрядчик', client: 'Заказчик', sender_details: 'Реквизиты подрядчика',
                client_details: 'Реквизиты заказчика', starts_on: 'Начало работ', ends_on: 'Окончание работ',
                valid_until: 'Действительно по', price_type: 'Вид цены', discount: 'Скидка', total: 'Итого', basis: 'Основание', notes: 'Условия',
                advance_percent: 'Аванс, %', change_type: 'Тип редакции',
                vat_mode: 'Режим НДС', vat_rate: 'Ставка НДС', vat_amount: 'Сумма НДС',
            })) {
                const readable = value => value == null || value === '' ? 'Не указано'
                    : ['total', 'vat_amount'].includes(key) ? formatMoney(value)
                    : ['discount', 'vat_rate'].includes(key) ? value + '%'
                    : key === 'vat_mode' ? ({ none: 'Без НДС', added: 'Сверху', included: 'Включён' })[value]
                    : key === 'change_type' ? ({ original: 'Исходная смета', revision: 'Новая редакция', additional_work: 'Допработы' })[value]
                    : key === 'price_type' ? (value === 'fixed' ? 'Твёрдая' : 'Приблизительная')
                    : ['starts_on', 'ends_on', 'valid_until'].includes(key) ? value.split('-').reverse().join('.') : value;
                const before = readable(previous[key]), after = readable(current[key]);
                if (before !== after) descriptions.push({ label, before, after });
            }
            return descriptions;
        }

        async function duplicate(item, changeType = 'revision') {
            const additional = changeType === 'additional_work';
            if (!window.confirm(additional ? 'Начать смету на допработы? Текущий редактор будет очищен.' : 'Заменить текущий черновик копией этого предложения?')) return;
            if (!item.snapshot.lines || (user.value && !item.internal_costs)) {
                await loadProposalDetails(item);
                const details = proposalDetails.value[item.id];
                item = details?.item;
                if (item) item.internal_costs = details?.internal_costs ?? {};
                if (!item) return;
            }
            const internalCosts = item.internal_costs ?? {};
            const { subtotal, total, discount_amount, advance, balance, vat_base, vat_amount, valid_until, lines, payments, change_type, variant, base_option, ...fields } = item.snapshot;
            const feedback = [item, ...(item.change_followups ?? [])].flatMap(entry => [
                entry.revision_comment ?? entry.comment,
                ...(entry.line_feedback ?? entry.positions ?? []).map(note => {
                    const name = note.name ?? lines[note.index]?.name;
                    return name ? name + ': ' + note.comment : note.comment;
                }),
            ]).filter(Boolean).join('\n').slice(0, 12000);
            draft.value = { ...terms, stages: [], ...fields, revision_context: additional ? '' : feedback, revision_of: item.id, change_type: changeType,
                client_record_id: records.value.clients.some(row => row.id === item.client_record_id) ? item.client_record_id : null,
                ...(additional ? { stages: [], starts_on: '', ends_on: '', notes: '' } : {}),
                payments: additional ? [] : (payments ?? []).map(({ label, percent, due_on }) => ({ label, percent, due_on, id: nextId++ })),
                lines: additional ? [line()] : lines.map(({ name, price, quantity, unit, stage, optional }, index) => ({
                ...line(name, price), quantity, unit: unit ?? 'усл.', stage, optional: Boolean(base_option && optional), cost: internalCosts[index] ?? ''
            })) };
            issued.value = null;
            draftId.value = null;
            navigation.push('/');
        }

        function newDraft() {
            if (!window.confirm('Очистить текущий черновик?')) return;
            draft.value = blankDraft();
            const profile = records.value.contractors[0];
            if (profile) selectContractor(profile.id);
            issued.value = null;
            draftId.value = null;
            error.value = '';
            navigation.push('/');
        }

        watch(page, async (path, _, onCleanup) => {
            const controller = new AbortController();
            onCleanup(() => {
                controller.abort();
                if (path === '/history') {
                    listRequest?.abort();
                    clearTimeout(searchTimer);
                }
            });
            shared.value = null;
            paymentReturn.value = null;
            operations.value = null;
            insights.value = null;
            insightsPeriod.value = { from: '', to: '' };
            paymentExceptions.value = null;
            clientName.value = '';
            clientVariant.value = '';
            changeComment.value = '';
            lineComments.value = {};
            error.value = '';
            loading.value = path !== '/';
            try {
                if (path.startsWith('/p/')) {
                    const endpoint = '/proposals/' + encodeURIComponent(route.params.token);
                    const proposal = await api(endpoint, undefined, controller.signal);
                    if (controller.signal.aborted) return;
                    shared.value = proposal;
                    if (proposal?.token) {
                        void session.then(() => {
                            if (!controller.signal.aborted) return api(endpoint + '/view', {}, controller.signal);
                        }).catch(() => {});
                    }
                    const attempt = route.query.payment;
                    if (typeof attempt === 'string' && /^[a-f0-9-]{36}$/i.test(attempt)) {
                        void followPaymentReturn(endpoint, attempt, controller.signal);
                    }
                    return;
                }
                await session;
                if (controller.signal.aborted) return;
                if (path === '/') {
                    const [items] = await Promise.all([
                        api('/catalog', undefined, controller.signal), loadTasks(true, controller.signal),
                    ]);
                    catalog.value = items;
                } else if (path === '/history') {
                    proposalDetails.value = {};
                projectCards.value = {};
                    await loadProposalList();
                } else if (path === '/today') {
                    taskFeed.value = emptyTasks();
                    if (user.value) void loadInsights(controller.signal);
                    await loadTasks(false, controller.signal);
                } else if (['/workspace', '/telegram-inbox'].includes(path)) {
                    history.value = await api('/proposals', undefined, controller.signal);
                    if (path === '/telegram-inbox' && user.value) await loadTelegramInbox(controller.signal);
                } else if (path === '/integrations' && user.value) {
                    await Promise.all([
                        api('/estimate-operations', undefined, controller.signal).then(result => { operations.value = result; }),
                        loadPaymentExceptions(1, controller.signal),
                    ]);
                }
            } catch (failure) {
                if (!controller.signal.aborted) error.value = failure.message;
            } finally {
                if (!controller.signal.aborted) loading.value = false;
            }
        }, { immediate: true });

        const catalogDialog = ref(null);
        const catalogSelection = ref({});
        const catalogChoices = computed(() => [
            ...catalog.value.map((item, index) => ({ ...item, key: 'catalog-' + index })),
            ...records.value.services.map(item => ({ ...item.data, key: 'service-' + item.id })),
        ]);
        const selectedServices = computed(() => catalogChoices.value.filter(item => catalogSelection.value[item.key] > 0));
        function openCatalog() {
            catalogSelection.value = {};
            catalogDialog.value.showModal();
        }
        function selectTypicalServices() {
            catalogSelection.value = Object.fromEntries(typicalServices(catalogChoices.value).map(item => [item.key, 1]));
        }
        function applyCatalog() {
            if (!selectedServices.value.length || importBase.value + selectedServices.value.length > 30) return;
            if (importBase.value === 0) draft.value.lines = [];
            for (const item of selectedServices.value) {
                addLine(item);
                draft.value.lines.at(-1).quantity = Math.min(999, Math.max(1, Math.trunc(catalogSelection.value[item.key])));
            }
            catalogDialog.value.close();
        }
        function nextProposalAction(item) {
            if (item.next_action === 'check_payment') return openReceipts(item);
            if (item.next_action === 'additional_work') return duplicate(item, 'additional_work');
            const details = document.getElementById('proposal-details-' + item.id);
            if (details) {
                details.open = true;
                details.querySelector('summary')?.focus();
            }
        }

        function addLine(item) {
            if (draft.value.lines.length < 30) draft.value.lines.push(item ? { ...line(item.name, item.price), unit: item.unit ?? 'усл.' } : line());
        }
        async function send(action) {
            if (pending.value) return;
            pending.value = true;
            error.value = '';
            notice.value = '';
            try { await action(); }
            catch (failure) { error.value = failure.message; }
            finally { pending.value = false; }
        }
        function openReview() {
            return send(async () => {
                const input = { ...payload(), draft_id: draftId.value };
                const result = await api('/review', input);
                reviewVariant.value = 'expanded';
                review.value = { ...result, input };
                reviewError.value = '';
                reviewDialog.value.showModal();
            });
        }
        async function issue() {
            if (pending.value || !review.value) return;
            pending.value = true;
            reviewError.value = '';
            try {
                issued.value = await api('/proposals', review.value.input);
                refreshTaskFeed();
                copied.value = false;
                reviewDialog.value.close();
                await copyLink();
            } catch (failure) { reviewError.value = failure.message; }
            finally { pending.value = false; }
        }
        function openClientChanges() {
            const section = document.getElementById('client-changes');
            if (section) section.open = true;
        }
        function accept() {
            const token = shared.value.token;
            return send(async () => {
                const result = await api('/proposals/' + token + '/accept', { name: clientName.value, variant: clientVariant.value || null });
                if (shared.value?.token === token) shared.value = { ...shared.value, ...result };
            });
        }
        function requestChanges() {
            const token = shared.value.token;
            return send(async () => {
                const positions = Object.entries(lineComments.value).filter(([, comment]) => comment.trim())
                    .map(([index, comment]) => ({ index: Number(index), comment: comment.trim() }));
                const result = await api('/proposals/' + token + '/changes', { comment: changeComment.value, positions });
                if (shared.value?.token === token) shared.value = { ...shared.value, ...result };
                changeComment.value = '';
                lineComments.value = {};
            });
        }
        function toggleArchive(item) {
            return send(async () => {
                await api('/proposals/' + item.token + '/archive', { archived: !item.archived_at, compact: true });
                delete proposalDetails.value[item.id];
                await loadProposalList(proposalPage.value);
                notice.value = item.archived_at ? 'Смета возвращена из архива.' : 'Смета перемещена в архив.';
            });
        }

        function refreshReceiptData(data, updateTasks = true) {
            receiptData.value = data;
            allocationInputs.value = data.summary.schedule.map((_, index) => data.reconciliation?.allocations[index] ? String(data.reconciliation.allocations[index] / 100) : '');
            checkoutInputs.value = Object.fromEntries(data.summary.schedule.map((payment, index) => [index, payment.checkout_url ?? '']));
            const row = history.value.find(item => item.id === receiptItem.value.id);
            if (row) row.payment_summary = data.summary;
            const listed = proposalList.value.items.find(item => item.id === receiptItem.value.id);
            if (listed) listed.payment_summary = data.summary;
            if (updateTasks) refreshTaskFeed();
        }

        function openReceipts(item) {
            return send(async () => {
                const data = await api('/proposals/' + item.token + '/receipts');
                receiptItem.value = item;
                resetBankFile();
                invoiceShare.value = null;
                invoiceEmail.value = null;
                refreshReceiptData(data, false);
                receiptInput.value = { index: data.summary.schedule.findIndex(payment => payment.remaining > 0),
                    amount: '', paid_on: moscowDay.format(new Date()), reference: '', request_id: crypto.randomUUID() };
                receiptsDialog.value.showModal();
            });
        }

        function saveReceipt() {
            return send(async () => {
                const { index, amount, paid_on, reference, request_id } = receiptInput.value;
                const cents = toCents(amount, 40_000_000_000_000);
                if (!cents) throw Error('Укажите сумму оплаты в рублях и копейках.');
                refreshReceiptData(await api('/proposals/' + receiptItem.value.token + '/receipts', {
                    payment_index: index, amount: cents, paid_on, reference, request_id,
                }));
                receiptInput.value.index = receiptData.value.summary.schedule.findIndex(payment => payment.remaining > 0);
                receiptInput.value.amount = receiptInput.value.reference = '';
                receiptInput.value.request_id = crypto.randomUUID();
            });
        }

        function voidReceipt(entry) {
            if (!window.confirm('Отменить запись об оплате?')) return;
            return send(async () => {
                refreshReceiptData(await api('/proposals/' + receiptItem.value.token + '/receipts/' + entry.id + '/void', {}));
                if (receiptInput.value.index === -1) receiptInput.value.index = entry.payment_index;
            });
        }
        function withdraw(item) {
            if (!window.confirm('Отозвать предложение? По этой ссылке клиент больше не сможет сообщить о согласии.')) return;
            return send(async () => {
                try {
                    const changed = await api('/proposals/' + item.token + '/withdraw', {});
                    history.value = history.value.map(row => row.id === changed.id ? { ...row, ...changed } : row);
                    if (page.value === '/history') {
                        delete proposalDetails.value[item.id];
                        await loadProposalList(proposalPage.value);
                    }
                    if (issued.value?.id === changed.id) issued.value = changed;
                } catch (failure) {
                    if (page.value === '/history') await loadProposalList(proposalPage.value);
                    throw failure;
                }
            });
        }
        const paymentReminder = ref('');
        const paymentReminderField = ref(null);
        const paymentReminderDialog = ref(null);
        const reminderFeedback = ref('');

        function openPaymentReminder(item) {
            const payment = item.payment;
            const url = new URL('/p/' + item.token, location.origin);
            paymentReminder.value = [
                'Здравствуйте!',
                'Напоминаем об оплате по смете ' + proposalNumber(item.id) + ' (' + item.snapshot.title + ').',
                payment.label + ': к оплате ' + formatMoney(payment.remaining) + '. Срок: ' + payment.due_on.split('-').reverse().join('.') + '.',
                'Смета: ' + url.href,
            ].join('\n\n');
            reminderFeedback.value = '';
            paymentReminderDialog.value.showModal();
        }

        async function copyPaymentReminder() {
            try {
                await navigator.clipboard.writeText(paymentReminder.value);
                reminderFeedback.value = 'Текст скопирован.';
            } catch {
                paymentReminderField.value.focus();
                paymentReminderField.value.select();
                reminderFeedback.value = 'Текст выделен. Скопируйте его вручную.';
            }
        }

        async function copyLink() {
            try {
                await navigator.clipboard.writeText(shareUrl.value);
                copied.value = true;
            } catch {
                shareField.value?.select();
            }
        }

        function addPayment() {
            if (draft.value.payments.length >= 12) return;
            draft.value.advance_percent = 0;
            draft.value.payments.push({ id: nextId++, label: '', percent: '' });
        }

        function inspectImport(file) {
            if (!file) return;
            importResult.value = null;
            return send(async () => {
                const data = new FormData();
                data.append('file', file);
                importResult.value = await api('/import-positions', data);
            });
        }

        const importBase = computed(() => draft.value.lines.length === 1 && !draft.value.lines[0].name
            && !unitPrice(draft.value.lines[0]) ? 0 : draft.value.lines.length);
        function applyImport() {
            if (!importResult.value || importResult.value.errors.length || !importResult.value.lines.length
                || importBase.value + importResult.value.lines.length > 30) return;
            if (importBase.value === 0) draft.value.lines = [];
            draft.value.lines.push(...importResult.value.lines.map(row => ({ ...row, id: nextId++ })));
            importDialog.value.close();
            importResult.value = null;
        }

        function events(item, children = history.value.filter(row => row.revision_of === item.id)) {
            const entries = [{ at: item.created_at, label: 'Смета выпущена' }];
            if (item.revision_of) entries[0].label += ' на основе ' + proposalNumber(item.revision_of);
            if (item.revision_requested_at) entries.push({ at: item.revision_requested_at, label: 'Клиент запросил правки', note: item.revision_comment });
            if (item.accepted_at) entries.push({ at: item.accepted_at, label: 'Клиент сообщил о согласии', note: item.accepted_by });
            if (item.withdrawn_at) entries.push({ at: item.withdrawn_at, label: 'Смета отозвана' });
            for (const version of children) {
                entries.push({ at: version.created_at, label: 'Выпущена версия ' + proposalNumber(version.id), token: version.token });
            }
            return entries.sort((a, b) => a.at.localeCompare(b.at));
        }
        const dateTime = value => new Intl.DateTimeFormat('ru-RU', { dateStyle: 'short', timeStyle: 'short',
            timeZone: 'Europe/Moscow' }).format(new Date(value.replace(' ', 'T') + 'Z'));

        return { insights, insightsPeriod, insightsError, loadInsights, durationLabel,
            batchDialog, batchFile, batchPreview, batchStages, batchResult, openBankBatch, setBatchFile, inspectBankBatch, applyBankBatch, downloadBankExceptions,
            invoiceShare, invoiceEmail, openInvoiceEmail, sendInvoiceEmail, refreshInvoiceStatuses, shareInvoice, revokeInvoiceShare, copyInvoiceLink, operations, paymentExceptions, paymentExceptionReasons, changePaymentExceptionPage, recheckPaymentException, paymentReturn, deliveryLabels, refreshOperations, paymentReminder, paymentReminderField, paymentReminderDialog, reminderFeedback, openPaymentReminder, copyPaymentReminder, clientVariant, reviewVariant, draftStatus, previewActualSize, recordFeedback, telegramFeedback, closeActionMenu, exchange, telegramStatus, checkTelegram, openClientChanges, catalogDialog, catalogSelection, catalogChoices, selectedServices, openCatalog, selectTypicalServices, applyCatalog, nextProposalAction, page, linkedDraft, catalog, history, shared, issued, clientName, pending, loading, error, draft, preview, shareUrl, copied,
            shareField, proposalNumber, formatMoney, addLine, issue, accept, copyLink, query, proposalList, proposalPage, loadProposalList, proposalDetails, loadProposalDetails, projectCards, loadProjectCard, draftSaved,
            duplicate, newDraft, withdraw, statusFilter, statusLabels, statusNames,
            pdfUrl: item => '/api/proposals/' + item.token + '/pdf', user, sessionReady, records, draftId, accountForm, register,
            accountDialog, authenticate, signOut, saveDraft, openDraft, selectClient, saveRecord, removeRecord, editing, notice,
            serviceSetDialog, serviceSetName, serviceSetSelection, openServiceSets, saveServiceSet, applyServiceSet,
            bankFile, bankFileGeneration, bankPreview, bankStages, bankLabels, resetBankFile, inspectBankReceipts, applyBankReceipts, issueInvoice, cancelInvoice,
            reviewDialog, review, reviewError, openReview, versions, changes, templateName, templateDialog, saveTemplate, useTemplate,
            activeClient, clientCard, clientProposals, clientDrafts, followUps, taskCounts, taskCount, todaySections, openTaskDraft, draftUpdatedLabel, changeComment, requestChanges, addStage, removeStage,
            forgot, resetForm, resetPassword, moveStage, openClientCard, addPayment, unitPrice, toCents, importDialog,
            importResult, inspectImport, applyImport, importBase, events, dateTime, selectContractor, archiveView,
            emailDialog, emailRecipient, openProposalEmail, sendProposalEmail, checkoutInputs, saveCheckoutLink,
            includeCompletedContacts, updateContactTask, allocationInputs, saveReconciliation, createProviderPayment, syncProviderPayment, lineComments, toggleArchive, receiptsDialog, receiptItem, receiptData, receiptInput, openReceipts, saveReceipt,
            voidReceipt, xlsxUrl: item => '/api/proposals/' + item.token + '/xlsx',
            telegramInbox, telegramReplies, loadTelegramInbox, replyTelegram,
            refreshTelegram: () => send(loadTelegramInbox) };
    },
}).use(router).mount('#app');
