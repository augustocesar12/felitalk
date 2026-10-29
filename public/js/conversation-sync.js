/* Serialize polling requests across the inbox and active chat in this tab. */
(() => {
    let running = false;
    const queue = [];
    function drain() {
        if (running || !queue.length) return;
        const { options, result } = queue.shift();
        if (document.hidden || !navigator.onLine || window.etecEmbedEnded) {
            result.reject({ status: 0 }, 'paused');
            drain();
            return;
        }
        running = true;
        jQuery.ajax(options)
            .done((...args) => result.resolve(...args))
            .fail((...args) => result.reject(...args))
            .always(() => { running = false; drain(); });
    }
    window.FeliTalkSync = {
        replyControls(initialCanReply, fields, actions) {
            let canReply = initialCanReply === true;
            let busy = false;
            const allowed = () => canReply && !window.etecEmbedEnded;
            const render = () => {
                fields.filter(Boolean).forEach(element => { element.disabled = !allowed(); });
                actions.filter(Boolean).forEach(element => { element.disabled = !allowed() || busy; });
            };
            render();
            return {
                update(conversation) {
                    if (typeof conversation?.can_reply === 'boolean') canReply = conversation.can_reply;
                    render();
                },
                begin() {
                    if (!allowed() || busy) return false;
                    busy = true;
                    render();
                    return true;
                },
                end() { busy = false; render(); },
            };
        },
        ajax(options) {
            const result = jQuery.Deferred();
            queue.push({ options, result });
            // Defer so all consumers have attached their callbacks before completion.
            window.setTimeout(drain, 0);
            return result.promise();
        },
    };
})();
