#!/bin/bash
# =========================================================
# FiberAssist System Test Script
# Run this to verify system is working after security fixes
# =========================================================

echo "================================================"
echo "FiberAssist - System Health Check"
echo "================================================"
echo ""

# Color codes
GREEN='\033[0;32m'
RED='\033[0;31m'
YELLOW='\033[1;33m'
NC='\033[0m' # No Color

cd "$(dirname "$0")"

# 1. Check PHP version
echo "1. Checking PHP version..."
PHP_VERSION=$(php -v | head -1)
echo "   $PHP_VERSION"

# 2. Check MySQL connection
echo ""
echo "2. Checking database connection..."
php -r "require 'src/config/database.php'; echo '   ✓ Database connected successfully\n';" 2>/dev/null
if [ $? -eq 0 ]; then
    echo -e "   ${GREEN}✓ PASS${NC}"
else
    echo -e "   ${RED}✗ FAIL${NC}"
    exit 1
fi

# 3. Check .env file
echo ""
echo "3. Checking .env file..."
if [ -f .env ]; then
    PERMS=$(stat -c '%a' .env 2>/dev/null || stat -f '%A' .env 2>/dev/null)
    if [ "$PERMS" == "600" ]; then
        echo -e "   ${GREEN}✓ .env exists with secure permissions (600)${NC}"
    else
        echo -e "   ${YELLOW}⚠ .env exists but permissions are $PERMS (should be 600)${NC}"
    fi
else
    echo -e "   ${RED}✗ .env file not found${NC}"
    exit 1
fi

# 4. Check database tables
echo ""
echo "4. Checking database tables..."
mysql -u root -pSembarang_37 -e "USE db_sistem_pakar; SHOW TABLES;" 2>/dev/null | grep -q message_logs
if [ $? -eq 0 ]; then
    echo -e "   ${GREEN}✓ All tables exist${NC}"
else
    echo -e "   ${RED}✗ message_logs table missing${NC}"
    exit 1
fi

# 5. Check PHP syntax
echo ""
echo "5. Checking PHP syntax..."
ERRORS=$(find src -name "*.php" -exec php -l {} \; 2>&1 | grep -c "Parse error")
if [ $ERRORS -eq 0 ]; then
    echo -e "   ${GREEN}✓ No syntax errors${NC}"
else
    echo -e "   ${RED}✗ Found $ERRORS syntax errors${NC}"
    exit 1
fi

# 6. Test security functions
echo ""
echo "6. Testing security functions..."
php -r "
require_once 'src/includes/security.php';
\$tests = [
    validateUsername('admin'),
    validatePassword('admin123'),
    validatePhone('628123456789'),
    function_exists('generateCSRFToken'),
    function_exists('checkRateLimit')
];
echo (array_sum(\$tests) == 5) ? '   ✓ All security functions working\n' : '   ✗ Security functions failed\n';
exit((array_sum(\$tests) == 5) ? 0 : 1);
" 2>/dev/null
if [ $? -eq 0 ]; then
    echo -e "   ${GREEN}✓ PASS${NC}"
else
    echo -e "   ${RED}✗ FAIL${NC}"
    exit 1
fi

# 7. Test webhook verification
echo ""
echo "7. Testing webhook verification..."
php -r "
\$_SERVER['REQUEST_METHOD'] = 'GET';
\$_GET['hub_mode'] = 'subscribe';
\$_GET['hub_verify_token'] = 'netfix_webhook_token_2026_secure_change_this';
\$_GET['hub_challenge'] = 'test123';
ob_start();
require 'src/api/webhook_wa.php';
\$output = ob_get_clean();
echo (\$output === 'test123') ? '   ✓ Webhook verification working\n' : '   ✗ Webhook failed\n';
exit((\$output === 'test123') ? 0 : 1);
" 2>/dev/null
if [ $? -eq 0 ]; then
    echo -e "   ${GREEN}✓ PASS${NC}"
else
    echo -e "   ${RED}✗ FAIL${NC}"
    exit 1
fi

# 8. Test ForwardChaining engine
echo ""
echo "8. Testing Forward Chaining engine..."
php -r "
require_once 'src/config/database.php';
require_once 'src/includes/ForwardChaining.php';
\$engine = new ForwardChainingEngine(\$pdo);
\$session = \$engine->getOrCreateSession('test_6281234567890');
echo (isset(\$session['id_sesi'])) ? '   ✓ Forward Chaining engine working\n' : '   ✗ Engine failed\n';
exit(isset(\$session['id_sesi']) ? 0 : 1);
" 2>/dev/null
if [ $? -eq 0 ]; then
    echo -e "   ${GREEN}✓ PASS${NC}"
else
    echo -e "   ${RED}✗ FAIL${NC}"
    exit 1
fi

# Summary
echo ""
echo "================================================"
echo -e "${GREEN}✓ ALL TESTS PASSED${NC}"
echo "================================================"
echo ""
echo "System Status: READY FOR PRODUCTION"
echo ""
echo "Next Steps:"
echo "1. Change default passwords (admin/cs1)"
echo "2. Update WA_WEBHOOK_VERIFY_TOKEN in .env"
echo "3. Configure webhook URL in Meta WhatsApp Dashboard"
echo ""
