// This file is part of Moodle - https://moodle.org/

import Ajax from 'core/ajax';

/**
 * Accessible incremental chat for one independent block placement.
 *
 * @module     block_aiassistant/chat
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const randomId = () => {
    if (window.crypto && typeof window.crypto.randomUUID === 'function') {
        return window.crypto.randomUUID();
    }
    return `request-${Date.now()}-${Math.random().toString(16).slice(2)}`;
};

const appendMessage = (container, role, text = '', formattedText = '', avatarUrl = '') => {
    const wrapper = document.createElement('div');
    wrapper.className = role === 'user'
        ? 'align-self-end d-flex flex-row-reverse align-items-start gap-2 mw-100'
        : 'align-self-start d-flex align-items-start gap-2 mw-100';
    if (avatarUrl) {
        const avatar = document.createElement('img');
        avatar.src = avatarUrl;
        avatar.alt = '';
        avatar.width = 24;
        avatar.height = 24;
        avatar.className = 'rounded-circle flex-shrink-0 mt-1';
        wrapper.append(avatar);
    }
    const message = document.createElement('div');
    message.className = role === 'user'
        ? 'bg-primary text-white rounded p-2 mw-100'
        : 'bg-light border rounded p-2 mw-100';
    message.dataset.role = role;
    if (role === 'assistant' && formattedText !== '') {
        // This HTML has already been converted and sanitised by Moodle's format_text().
        message.innerHTML = formattedText;
    } else {
        message.textContent = text;
    }
    wrapper.append(message);
    container.append(wrapper);
    return message;
};

const parseEventBlock = (block) => {
    let type = 'message';
    const data = [];
    block.split(/\r?\n/).forEach((line) => {
        if (line.startsWith('event:')) {
            type = line.slice(6).trim();
        } else if (line.startsWith('data:')) {
            data.push(line.slice(5).trimStart());
        }
    });
    if (!data.length) {
        return null;
    }
    return {type, data: JSON.parse(data.join('\n'))};
};

const requestState = (config, conversation = '') => Ajax.call([{
    methodname: 'block_aiassistant_get_conversation_state',
    args: {placement: config.placement, conversation},
}])[0];

const populateConversations = (select, items, selected, newConversationLabel) => {
    select.replaceChildren(new Option(newConversationLabel, '', false, selected === ''));
    items.forEach((item) => {
        select.add(new Option(item.title, item.publicid, false, item.publicid === selected));
    });
};

const consumeStream = async(response, responseMessage, setConversation) => {
    const reader = response.body.getReader();
    const decoder = new TextDecoder();
    let buffer = '';
    let failed = false;
    let done = false;
    while (!done) {
        const chunk = await reader.read();
        const {value} = chunk;
        done = chunk.done;
        buffer += decoder.decode(value || new Uint8Array(), {stream: !done});
        const blocks = buffer.split(/\r?\n\r?\n/);
        buffer = blocks.pop() || '';
        for (const block of blocks) {
            const item = parseEventBlock(block);
            if (!item) {
                continue;
            }
            if (item.type === 'run') {
                setConversation(item.data.conversationpublicid || '');
            } else if (item.type === 'text.delta') {
                responseMessage.textContent += item.data.payload?.text || '';
            } else if (item.type === 'response.failed') {
                failed = true;
            }
        }
    }
    return failed;
};

/**
 * Initialise one block without sharing state with other placements on the page.
 *
 * @param {Object} config URLs, identifiers, session key, and translated labels.
 */
export const init = (config) => {
    const root = document.getElementById(config.rootId);
    if (!root || root.dataset.chatInitialised === 'true') {
        return;
    }
    const blockShell = config.hideBlockShell ? root.closest('[data-block="aiassistant"]') : null;
    const portal = root.closest('[data-aiassistant-portal]');
    if (portal && portal.parentElement !== document.body) {
        // Escape block/theme stacking contexts before Bootstrap creates its backdrop.
        document.body.append(portal);
    }
    if (blockShell) {
        blockShell.hidden = true;
    }
    root.dataset.chatInitialised = 'true';
    if (!config.chatReady) {
        return;
    }
    const form = root.querySelector('[data-action="send"]');
    const input = root.querySelector('[data-region="input"]');
    const messages = root.querySelector('[data-region="messages"]');
    const status = root.querySelector('[data-region="status"]');
    const submit = root.querySelector('[data-action="submit"]');
    const stop = root.querySelector('[data-action="stop"]');
    const conversationSelect = root.querySelector('[data-region="conversation"]');
    const newConversation = root.querySelector('[data-action="new-conversation"]');
    let conversation = '';
    let controller = null;

    const renderState = (state) => {
        conversation = state.selected || '';
        populateConversations(
            conversationSelect,
            state.conversations,
            conversation,
            config.newConversation
        );
        messages.replaceChildren();
        if (!state.messages.length && config.welcomeMessage) {
            const welcome = appendMessage(messages, 'assistant', config.welcomeMessage, '', config.avatarUrl);
            welcome.dataset.role = 'welcome';
        }
        state.messages.forEach((item) => {
            if (!['user', 'assistant'].includes(item.role)) {
                return;
            }
            const text = item.text || (item.role === 'assistant' ? config.responseFailed : '');
            const avatarUrl = item.role === 'user' ? config.userAvatarUrl : config.avatarUrl;
            const element = appendMessage(
                messages, item.role, text, item.formattedtext || '', avatarUrl
            );
            if (item.status === 'failed') {
                element.classList.add('text-danger');
            } else if (item.status === 'cancelled') {
                element.classList.add('text-muted');
            }
        });
    };

    const loadState = async(requested = '') => {
        conversationSelect.disabled = true;
        newConversation.disabled = true;
        input.disabled = true;
        submit.disabled = true;
        try {
            renderState(await requestState(config, requested));
            status.textContent = '';
        } catch {
            status.textContent = config.historyFailed;
        } finally {
            conversationSelect.disabled = false;
            newConversation.disabled = false;
            input.disabled = false;
            submit.disabled = false;
        }
    };

    conversationSelect.addEventListener('change', () => {
        if (conversationSelect.value === '') {
            conversation = '';
            messages.replaceChildren();
            input.focus();
        } else {
            loadState(conversationSelect.value);
        }
    });
    newConversation.addEventListener('click', () => {
        conversation = '';
        conversationSelect.value = '';
        messages.replaceChildren();
        status.textContent = '';
        input.focus();
    });

    root.querySelectorAll('[data-action="starter"]').forEach((button) => {
        button.addEventListener('click', () => {
            input.value = button.dataset.message || '';
            input.focus();
        });
    });

    stop.addEventListener('click', () => controller?.abort());
    form.addEventListener('submit', async(event) => {
        event.preventDefault();
        const text = input.value.trim();
        if (!text || controller) {
            return;
        }
        appendMessage(messages, 'user', text, '', config.userAvatarUrl);
        const responseMessage = appendMessage(messages, 'assistant', '', '', config.avatarUrl);
        input.value = '';
        input.disabled = true;
        submit.disabled = true;
        conversationSelect.disabled = true;
        newConversation.disabled = true;
        stop.hidden = false;
        status.textContent = '';
        controller = new AbortController();

        const body = new URLSearchParams({
            sesskey: config.sesskey,
            clientrequestid: randomId(),
            message: text,
            ...(conversation ? {conversation} : {placement: config.placement}),
        });
        try {
            const response = await fetch(config.streamUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8'},
                body,
                signal: controller.signal,
            });
            if (!response.ok || !response.body) {
                throw new Error(`HTTP ${response.status}`);
            }
            const failed = await consumeStream(response, responseMessage, (publicid) => {
                conversation = publicid || conversation;
            });
            if (failed || responseMessage.textContent === '') {
                responseMessage.textContent = config.responseFailed;
                responseMessage.classList.add('text-danger');
            }
        } catch (error) {
            const cancelled = error.name === 'AbortError';
            responseMessage.textContent = cancelled ? config.responseStopped : config.responseFailed;
            responseMessage.classList.add(cancelled ? 'text-muted' : 'text-danger');
        } finally {
            controller = null;
            input.disabled = false;
            submit.disabled = false;
            conversationSelect.disabled = false;
            newConversation.disabled = false;
            stop.hidden = true;
            input.focus();
            if (conversation) {
                requestState(config, conversation).then((state) => {
                    renderState(state);
                    return state;
                }).catch(() => {
                    status.textContent = config.historyFailed;
                    return null;
                });
            }
        }
    });
    loadState();
};
