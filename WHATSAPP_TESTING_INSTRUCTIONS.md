# 📱 WHATSAPP TESTING INSTRUCTIONS - PHASE 7

## ✅ LOCALTUNNEL STATUS: RUNNING

**Tunnel URL:** `https://gentle-nails-decide.loca.lt`  
**Local Port:** 80 (Apache)  
**Status:** ✅ Active  
**PID:** 5271

---

## 🚀 STEP-BY-STEP TESTING GUIDE

### STEP 1: Bypass Localtunnel Protection ✅ (DO THIS FIRST!)

**IMPORTANT:** Localtunnel has a protection page that must be bypassed before webhook will work.

1. **Open in browser:**
   ```
   https://gentle-nails-decide.loca.lt
   ```

2. **You will see:** "Tunnel Password" or "Click to Continue"

3. **Action:** Click **"Click to Continue"** button

4. **Expected:** Redirect to Apache default page or FiberAssist page (this is normal)

5. **Verify bypass successful:** Try opening:
   ```
   https://gentle-nails-decide.loca.lt/FiberAssist/public/dashboard/
   ```
   Should show dashboard login page

---

### STEP 2: Configure Webhook at Meta Console

**After bypass is successful, immediately configure webhook:**

1. **Open Meta Developer Console:**
   ```
   https://developers.facebook.com/apps
   ```

2. **Select App:** `wa project fiberassist`

3. **Go to:** WhatsApp → Configuration → Webhook Settings

4. **Click:** "Edit" button

5. **Enter Configuration:**
   ```
   Callback URL: https://gentle-nails-decide.loca.lt/FiberAssist/src/api/webhook_wa.php
   Verify Token: netfix_webhook_token_2026_secure_change_this
   ```

6. **Click:** "Verify and Save"

7. **Expected:** ✅ Green checkmark "Webhook verified successfully"

8. **Subscribe to events:**
   - ✅ Check: `messages`
   - Click "Subscribe"

---

### STEP 3: Test Webhook (Before Live WhatsApp)

**Test webhook verification manually:**

```bash
curl -X GET "https://gentle-nails-decide.loca.lt/FiberAssist/src/api/webhook_wa.php?hub.mode=subscribe&hub.verify_token=netfix_webhook_token_2026_secure_change_this&hub.challenge=test123"
```

**Expected Response:** `test123`

---

### STEP 4: Send Test WhatsApp Message 📱

**Send to Bot Number:** `+6289681858965`

**Test Script:**

#### Test 1: START Command
```
Message: START
Expected: Welcome message with options (1 or 2)
```

#### Test 2: Internet Mati + LOS Merah
```
1. Send: START
2. Bot replies: Welcome + options
3. Send: 1
4. Bot replies: LOS question
5. Send: 1
6. Bot replies: Diagnosis K01 (Kabel Putus) + Ticket number
```

#### Test 3: Internet Lambat + 1 Device
```
1. Send: RESET
2. Bot replies: Welcome
3. Send: 2
4. Bot replies: Device question
5. Send: 1
6. Bot replies: Diagnosis K04 (Perangkat Client)
```

#### Test 4: RESET Command
```
Message: RESET
Expected: Session reset + welcome message
```

---

### STEP 5: Monitor Logs Real-Time 📊

**Open new terminal and monitor:**

```bash
# Terminal 1: Webhook logs
tail -f /home/gopal-ichiro/Documents/FiberAssist/logs/webhook_wa.log

# Terminal 2: Tunnel logs
tail -f /home/gopal-ichiro/Documents/FiberAssist/logs/tunnel.log

# Terminal 3: Apache error logs (if needed)
sudo tail -f /var/log/apache2/error.log
```

---

### STEP 6: Check Database Updates

**After sending messages, verify database:**

```bash
# Check session created
mysql -u root -pSembarang_37 -e "
USE db_sistem_pakar;
SELECT id_sesi, no_wa, step, status, updated_at 
FROM sesi_diagnosa 
ORDER BY updated_at DESC 
LIMIT 5;
"

# Check tickets created
mysql -u root -pSembarang_37 -e "
USE db_sistem_pakar;
SELECT no_tiket, no_wa, kode_kerusakan, status_tiket, created_at 
FROM tiket_gangguan 
ORDER BY created_at DESC 
LIMIT 5;
"

# Check message logs
mysql -u root -pSembarang_37 -e "
USE db_sistem_pakar;
SELECT message_id, wa_id, status, direction, created_at 
FROM message_logs 
ORDER BY created_at DESC 
LIMIT 10;
"
```

---

## ✅ SUCCESS CRITERIA

Your test is successful if:

- [x] Localtunnel running
- [ ] Bypass page completed
- [ ] Webhook verified in Meta Console ✅
- [ ] Bot responds to "START" within 3 seconds
- [ ] Complete diagnosis flow works end-to-end
- [ ] Ticket auto-generated for teknisi cases
- [ ] Session stored in database
- [ ] Messages logged in message_logs table
- [ ] Dashboard shows new tickets
- [ ] No errors in webhook logs

---

## 🔧 TROUBLESHOOTING

### Problem: Webhook verification fails at Meta

**Solutions:**
1. Make sure bypass page completed first
2. Wait 1-2 minutes after bypass
3. Check tunnel URL is correct (copy from logs)
4. Verify token matches exactly
5. Try verification again

**Check webhook manually:**
```bash
curl -I https://gentle-nails-decide.loca.lt/FiberAssist/src/api/webhook_wa.php
```
Should return HTTP 200 or 403 (not 404)

---

### Problem: Bot doesn't respond to WhatsApp

**Checklist:**
- [ ] Webhook verified successfully? (green checkmark in Meta)
- [ ] `messages` event subscribed?
- [ ] Localtunnel still running? (check with `ps aux | grep localtunnel`)
- [ ] Apache running? (`systemctl status apache2`)
- [ ] Check logs: `tail -f logs/webhook_wa.log`

**Manual check:**
```bash
# Simulate incoming message
curl -X POST https://gentle-nails-decide.loca.lt/FiberAssist/src/api/webhook_wa.php \
  -H "Content-Type: application/json" \
  -d '{
    "entry": [{
      "changes": [{
        "value": {
          "messages": [{
            "from": "628123456789",
            "type": "text",
            "text": {"body": "START"}
          }]
        }
      }]
    }]
  }'
```

---

### Problem: Tunnel URL changed/expired

**Solution:**
1. Stop old tunnel: `kill $(cat logs/tunnel.pid)`
2. Start new tunnel: `npx localtunnel --port 80`
3. Get new URL from output
4. Update webhook in Meta Console with new URL
5. Bypass protection page again

---

### Problem: 503 Service Unavailable

**Cause:** Protection page not bypassed

**Solution:** 
1. Open `https://gentle-nails-decide.loca.lt` in browser
2. Click "Continue"
3. Wait 1-2 minutes
4. Try webhook verification again

---

## 📊 EXPECTED PERFORMANCE

```
✓ Webhook verification: < 500ms
✓ Bot response time: < 3 seconds
✓ Database write: < 100ms
✓ Message delivery: < 2 seconds
```

---

## 🎯 TESTING CHECKLIST

### Basic Functionality
- [ ] Webhook verified at Meta Console
- [ ] Bot responds to "START"
- [ ] Bot responds to "RESET"
- [ ] Bot responds to "1" (Internet Mati)
- [ ] Bot responds to "2" (Internet Lambat)
- [ ] Invalid input shows error message

### Diagnosis Flows
- [ ] Flow 1: Internet Mati + LOS Merah → K01 + Ticket
- [ ] Flow 2: Internet Mati + PON Off → K02 + Ticket
- [ ] Flow 3: Internet Lambat + 1 Device → K04 (no ticket)
- [ ] Flow 4: Internet Lambat + All Devices → K05 + Ticket

### Data Persistence
- [ ] Session created in sesi_diagnosa table
- [ ] Session status = ACTIVE during diagnosis
- [ ] Session status = COMPLETED after diagnosis
- [ ] Ticket created in tiket_gangguan table
- [ ] Messages logged in message_logs table
- [ ] hasil_diagnosa JSON stored correctly

### Multi-User Testing
- [ ] 2-3 users can chat simultaneously
- [ ] Sessions isolated (no data leak)
- [ ] All tickets generated correctly

### Error Handling
- [ ] Invalid input handled gracefully
- [ ] Network errors logged
- [ ] Failed messages tracked in message_logs

---

## 📱 QUICK TEST COMMANDS

### Start Testing:
```bash
# 1. Check tunnel running
ps aux | grep localtunnel

# 2. Monitor logs
tail -f logs/webhook_wa.log

# 3. Send WhatsApp: "START" to +6289681858965

# 4. Check response time
# 5. Verify in dashboard
```

### Stop Tunnel (When Done):
```bash
kill $(cat logs/tunnel.pid)
rm logs/tunnel.pid logs/tunnel.log
```

---

## 🆘 NEED HELP?

**Check Status:**
```bash
cd /home/gopal-ichiro/Documents/FiberAssist
./test_system.sh
```

**View Recent Logs:**
```bash
tail -50 logs/webhook_wa.log
```

**Check Database:**
```bash
mysql -u root -pSembarang_37 -e "USE db_sistem_pakar; SELECT COUNT(*) as active_sessions FROM sesi_diagnosa WHERE status='ACTIVE';"
```

---

**Testing Started:** 2026-12-08  
**Tunnel URL:** https://gentle-nails-decide.loca.lt  
**Bot Number:** +6289681858965  
**Status:** ✅ READY FOR TESTING
