with open('app.py', 'r', encoding='utf-8') as f:
    code = f.read()

start_marker = "@app.route('/zender-webhook', methods=['GET', 'POST'])"
end_marker = "@app.route('/woocommerce-webhook', methods=['GET', 'POST'])"

start_idx = code.find(start_marker)
end_idx = code.find(end_marker, start_idx)

if start_idx != -1 and end_idx != -1:
    new_route = '''@app.route('/', methods=['GET', 'POST'])
@app.route('/zender-webhook', methods=['GET', 'POST'])
def zender_webhook():
    if request.method == 'GET':
        if prefers_html_response():
            return render_status_page(
                'Zender WooCommerce Bot',
                'La app está corriendo y lista para recibir mensajes de WhatsApp desde Zender.',
                '/zender-webhook',
            )
        return jsonify({'status': 'ok', 'message': 'Zender WooCommerce bot is running.'})
    payload = parse_payload()
    app.logger.info('Incoming payload type=%s data=%s', payload.get('type'), payload.get('data'))
    if not valid_secret(payload.get('secret')):
        return jsonify({'error': 'Invalid webhook secret'}), 403
    payload_type = payload.get('type')
    payload_data = payload.get('data') or {}
    event_id = payload_data.get('id')
    event_key = f"{payload_type}:{event_id}" if payload_type and event_id else None
    if event_seen(event_key):
        return jsonify({'status': 'duplicate'}), 200
    
    try:
        if payload_type == 'whatsapp':
            handle_whatsapp(payload_data)
        else:
            app.logger.info('Tipo de payload no soportado: %s', payload_type)
        mark_event(event_key)
        return jsonify({'status': 'processed'}), 200
    except IntegrationError as exc:
        app.logger.exception('Webhook processing error: %s', exc)
        return jsonify({'error': str(exc)}), 500
    except Exception as exc:
        app.logger.exception('Unexpected webhook error: %s', exc)
        return jsonify({'error': 'Internal server error'}), 500


'''
    code = code[:start_idx] + new_route + code[end_idx:]
    with open('app.py', 'w', encoding='utf-8') as f:
        f.write(code)
    print("PATCH_SYNC_SUCCESS")
else:
    print("MARKERS_NOT_FOUND", start_idx, end_idx)
