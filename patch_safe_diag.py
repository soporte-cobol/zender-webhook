with open('app.py', 'r', encoding='utf-8') as f:
    code = f.read()

start_marker = "def diagnostico_page():"
end_marker = "@app.route('/woocommerce-webhook'"
start_idx = code.find(start_marker)
end_idx = code.find(end_marker, start_idx) if start_idx != -1 else -1

# Let's inspect where diagnostico_page ends or where the routes are
print("start_idx:", start_idx, "end_idx:", end_idx)