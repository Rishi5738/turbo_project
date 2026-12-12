/**
 * Global Form Validation & Searchable State/City Combobox for ERP
 * - Phone: Exactly 10 digits only, blocks alphabets & special chars on keydown/input/paste
 * - Email: Strict email format validation
 * - PAN: Auto-converts to uppercase, strictly validates 5 letters + 4 digits + 1 letter
 * - GSTIN: Auto-converts to uppercase, 15-char format validation
 * - PIN Code: Exactly 6 digits only
 * - State & City: Searchable dropdowns with instant filtering and cross-linking
 * - Form Submission Gatekeeper: Validates all required & format-checked fields,
 *   displays clear inline and banner error messages, prevents submission when invalid.
 */
(function () {
  'use strict';

  // -------------------------------------------------------------
  // 1. DATASET: INDIAN STATES & CITIES
  // -------------------------------------------------------------
  var STATES_DATA = [
    {
      state: 'Andhra Pradesh',
      code: '37',
      cities: ['Visakhapatnam', 'Vijayawada', 'Guntur', 'Nellore', 'Kurnool', 'Kakinada', 'Rajahmundry', 'Tirupati', 'Kadapa', 'Anantapur', 'Eluru', 'Vizianagaram', 'Ongole', 'Nandyal', 'Machilipatnam', 'Adoni', 'Tenali', 'Proddatur', 'Chittoor', 'Hindupur', 'Bhimavaram', 'Madanapalle', 'Guntakal', 'Srikakulam']
    },
    {
      state: 'Arunachal Pradesh',
      code: '12',
      cities: ['Itanagar', 'Naharlagun', 'Pasighat', 'Tawang', 'Ziro', 'Bomdila', 'Tezu']
    },
    {
      state: 'Assam',
      code: '18',
      cities: ['Guwahati', 'Silchar', 'Dibrugarh', 'Jorhat', 'Nagaon', 'Tinsukia', 'Tezpur', 'Bongaigaon', 'Karimganj', 'Sivasagar', 'Goalpara', 'Dhubri', 'North Lakhimpur', 'Barpeta', 'Diphu']
    },
    {
      state: 'Bihar',
      code: '10',
      cities: ['Patna', 'Gaya', 'Bhagalpur', 'Muzaffarpur', 'Purnia', 'Darbhanga', 'Bihar Sharif', 'Arrah', 'Begusarai', 'Katihar', 'Munger', 'Chhapra', 'Danapur', 'Bettiah', 'Saharsa', 'Sasaram', 'Hajipur', 'Dehri', 'Siwan', 'Motihari']
    },
    {
      state: 'Chhattisgarh',
      code: '22',
      cities: ['Raipur', 'Bhilai', 'Bilaspur', 'Korba', 'Rajnandgaon', 'Jagdalpur', 'Raigarh', 'Ambikapur', 'Dhamtari', 'Mahasamund', 'Durg', 'Champa']
    },
    {
      state: 'Goa',
      code: '30',
      cities: ['Panaji', 'Margao', 'Vasco da Gama', 'Mapusa', 'Ponda', 'Bicholim', 'Curchorem', 'Canacona']
    },
    {
      state: 'Gujarat',
      code: '24',
      cities: ['Ahmedabad', 'Surat', 'Vadodara', 'Rajkot', 'Bhavnagar', 'Jamnagar', 'Junagadh', 'Gandhinagar', 'Anand', 'Navsari', 'Morbi', 'Nadiad', 'Surendranagar', 'Bharuch', 'Mehsana', 'Bhuj', 'Porbandar', 'Vapi', 'Valsad', 'Veraval', 'Godhra', 'Patan', 'Kalol', 'Dahod', 'Ankleshwar', 'Gandhidham']
    },
    {
      state: 'Haryana',
      code: '06',
      cities: ['Gurugram', 'Faridabad', 'Panipat', 'Ambala', 'Yamunanagar', 'Rohtak', 'Hisar', 'Karnal', 'Sonipat', 'Panchkula', 'Sirsa', 'Bhiwani', 'Bahadurgarh', 'Jind', 'Thanesar', 'Kaithal', 'Rewari', 'Palwal']
    },
    {
      state: 'Himachal Pradesh',
      code: '02',
      cities: ['Shimla', 'Dharamshala', 'Solan', 'Mandi', 'Baddi', 'Kullu', 'Bilaspur', 'Hamirpur', 'Nahan', 'Una', 'Kangra', 'Chamba', 'Paonta Sahib', 'Manali']
    },
    {
      state: 'Jharkhand',
      code: '20',
      cities: ['Ranchi', 'Jamshedpur', 'Dhanbad', 'Bokaro Steel City', 'Deoghar', 'Hazaribagh', 'Giridih', 'Ramgarh', 'Medininagar', 'Chirkunda', 'Phusro']
    },
    {
      state: 'Karnataka',
      code: '29',
      cities: ['Bengaluru', 'Mysuru', 'Hubballi-Dharwad', 'Mangaluru', 'Belagavi', 'Davanagere', 'Ballari', 'Vijayapura', 'Shivamogga', 'Tumakuru', 'Raichur', 'Bidar', 'Hosapete', 'Gadag-Betageri', 'Robertsonpet', 'Hassan', 'Bhadravati', 'Chitradurga', 'Udupi', 'Kolar', 'Mandya', 'Chikkamagaluru']
    },
    {
      state: 'Kerala',
      code: '32',
      cities: ['Thiruvananthapuram', 'Kochi', 'Kozhikode', 'Kollam', 'Thrissur', 'Kannur', 'Alappuzha', 'Palakkad', 'Kottayam', 'Malappuram', 'Manjeri', 'Thalassery', 'Ponnani', 'Vatakara', 'Kanhangad', 'Payyanur', 'Koyilandy']
    },
    {
      state: 'Madhya Pradesh',
      code: '23',
      cities: ['Indore', 'Bhopal', 'Jabalpur', 'Gwalior', 'Ujjain', 'Sagar', 'Dewas', 'Satna', 'Ratlam', 'Rewa', 'Murwara (Katni)', 'Singrauli', 'Burhanpur', 'Khandwa', 'Bhind', 'Chhindwara', 'Guna', 'Shivpuri', 'Vidisha', 'Damoh']
    },
    {
      state: 'Maharashtra',
      code: '27',
      cities: ['Mumbai', 'Pune', 'Nagpur', 'Nashik', 'Aurangabad (Chhatrapati Sambhajinagar)', 'Solapur', 'Thane', 'Kolhapur', 'Navi Mumbai', 'Amravati', 'Jalgaon', 'Akola', 'Nanded', 'Sangli', 'Malegaon', 'Dhule', 'Ahmednagar', 'Chandrapur', 'Parbhani', 'Ichalkaranji', 'Jalna', 'Bhiwandi', 'Panvel', 'Satara', 'Latur', 'Wardha', 'Vasai-Virar']
    },
    {
      state: 'Manipur',
      code: '14',
      cities: ['Imphal', 'Churachandpur', 'Thoubal', 'Bishnupur', 'Kakching']
    },
    {
      state: 'Meghalaya',
      code: '17',
      cities: ['Shillong', 'Tura', 'Jowai', 'Nongpoh', 'Cherrapunji']
    },
    {
      state: 'Mizoram',
      code: '15',
      cities: ['Aizawl', 'Lunglei', 'Champhai', 'Serchhip', 'Kolasib']
    },
    {
      state: 'Nagaland',
      code: '13',
      cities: ['Dimapur', 'Kohima', 'Mokokchung', 'Tuensang', 'Wokha']
    },
    {
      state: 'Odisha',
      code: '21',
      cities: ['Bhubaneswar', 'Cuttack', 'Rourkela', 'Berhampur', 'Sambalpur', 'Puri', 'Balasore', 'Bhadrak', 'Baripada', 'Jharsuguda', 'Bargarh', 'Jeypore', 'Angul', 'Rayagada', 'Dhenkanal']
    },
    {
      state: 'Punjab',
      code: '03',
      cities: ['Ludhiana', 'Amritsar', 'Jalandhar', 'Patiala', 'Bathinda', 'Mohali (SAS Nagar)', 'Hoshiarpur', 'Batala', 'Pathankot', 'Moga', 'Abohar', 'Malerkotla', 'Khanna', 'Phagwara', 'Muktsar', 'Barnala', 'Firozpur', 'Kapurthala']
    },
    {
      state: 'Rajasthan',
      code: '08',
      cities: ['Jaipur', 'Jodhpur', 'Kota', 'Bikaner', 'Ajmer', 'Udaipur', 'Bhilwara', 'Alwar', 'Bharatpur', 'Sikar', 'Sri Ganganagar', 'Pali', 'Chittorgarh', 'Kishangarh', 'Beawar', 'Hanumangarh', 'Dholpur', 'Sawai Madhopur', 'Churu']
    },
    {
      state: 'Sikkim',
      code: '11',
      cities: ['Gangtok', 'Namchi', 'Geyzing', 'Mangan', 'Rangpo']
    },
    {
      state: 'Tamil Nadu',
      code: '33',
      cities: ['Chennai', 'Coimbatore', 'Madurai', 'Tiruchirappalli', 'Salem', 'Tiruppur', 'Erode', 'Vellore', 'Thoothukudi', 'Dindigul', 'Thanjavur', 'Ranipet', 'Sivakasi', 'Karur', 'Udhagamandalam (Ooty)', 'Hosur', 'Nagercoil', 'Kanchipuram', 'Tirunelveli', 'Cuddalore', 'Kumbakonam', 'Tiruvannamalai', 'Pollachi', 'Rajapalayam', 'Pudukkottai', 'Vaniyambadi', 'Ambur', 'Nagapattinam']
    },
    {
      state: 'Telangana',
      code: '36',
      cities: ['Hyderabad', 'Warangal', 'Nizamabad', 'Karimnagar', 'Ramagundam', 'Khammam', 'Mahbubnagar', 'Nalgonda', 'Adilabad', 'Suryapet', 'Miryalaguda', 'Siddipet', 'Mancherial']
    },
    {
      state: 'Tripura',
      code: '16',
      cities: ['Agartala', 'Dharmanagar', 'Udaipur', 'Kailashahar', 'Belonia', 'Khowai']
    },
    {
      state: 'Uttar Pradesh',
      code: '09',
      cities: ['Lucknow', 'Kanpur', 'Ghaziabad', 'Agra', 'Meerut', 'Varanasi', 'Prayagraj (Allahabad)', 'Bareilly', 'Aligarh', 'Moradabad', 'Noida', 'Greater Noida', 'Firozabad', 'Jhansi', 'Muzaffarnagar', 'Mathura', 'Gorakhpur', 'Saharanpur', 'Ayodhya', 'Rampur', 'Shahjahanpur', 'Farrukhabad', 'Hapur', 'Mirzapur', 'Sitapur']
    },
    {
      state: 'Uttarakhand',
      code: '05',
      cities: ['Dehradun', 'Haridwar', 'Roorkee', 'Haldwani', 'Rudrapur', 'Kashipur', 'Rishikesh', 'Kotdwar', 'Ramnagar', 'Pithoragarh', 'Nainital', 'Mussoorie']
    },
    {
      state: 'West Bengal',
      code: '19',
      cities: ['Kolkata', 'Howrah', 'Durgapur', 'Asansol', 'Siliguri', 'Bardhaman', 'Malda', 'Kharagpur', 'Haldia', 'Habra', 'Shantipur', 'Dankuni', 'Dhulian', 'Ranaghat', 'Darjeeling', 'Jalpaiguri', 'Krishnanagar', 'Midnapore', 'Berhampore']
    },
    {
      state: 'Andaman and Nicobar Islands',
      code: '35',
      cities: ['Port Blair', 'Car Nicobar']
    },
    {
      state: 'Chandigarh',
      code: '04',
      cities: ['Chandigarh']
    },
    {
      state: 'Dadra and Nagar Haveli and Daman and Diu',
      code: '26',
      cities: ['Daman', 'Diu', 'Silvassa']
    },
    {
      state: 'Delhi',
      code: '07',
      cities: ['New Delhi', 'Central Delhi', 'North Delhi', 'South Delhi', 'East Delhi', 'West Delhi', 'Dwarka', 'Rohini', 'Connaught Place', 'Karol Bagh', 'Saket', 'Chandni Chowk', 'Janakpuri', 'Laxmi Nagar', 'Vasant Kunj', 'Mayur Vihar', 'Okhla', 'Narela']
    },
    {
      state: 'Jammu and Kashmir',
      code: '01',
      cities: ['Srinagar', 'Jammu', 'Anantnag', 'Baramulla', 'Udhampur', 'Sopore', 'Kathua', 'Rajouri', 'Punch', 'Pulwama']
    },
    {
      state: 'Ladakh',
      code: '38',
      cities: ['Leh', 'Kargil']
    },
    {
      state: 'Lakshadweep',
      code: '31',
      cities: ['Kavaratti', 'Agatti', 'Amini', 'Andrott']
    },
    {
      state: 'Puducherry',
      code: '34',
      cities: ['Puducherry', 'Karaikal', 'Mahe', 'Yanam']
    }
  ];

  var ALL_STATES = STATES_DATA.map(function (s) { return s.state; });
  var CITY_TO_STATE_MAP = {};
  STATES_DATA.forEach(function (s) {
    s.cities.forEach(function (c) {
      if (!CITY_TO_STATE_MAP[c.toLowerCase()]) {
        CITY_TO_STATE_MAP[c.toLowerCase()] = s.state;
      }
    });
  });

  // -------------------------------------------------------------
  // 2. INPUT TYPE IDENTIFIERS
  // -------------------------------------------------------------
  function isPhoneField(el) {
    if (!el || el.tagName !== 'INPUT') return false;
    if (el.dataset.validate === 'phone' || el.type === 'tel') return true;
    var n = (el.name || '').toLowerCase(), id = (el.id || '').toLowerCase();
    return (n.indexOf('phone') > -1 || n.indexOf('mobile') > -1 || id.indexOf('phone') > -1 || id.indexOf('mobile') > -1) &&
           n.indexOf('phonecode') === -1;
  }

  function isEmailField(el) {
    if (!el || el.tagName !== 'INPUT') return false;
    if (el.dataset.validate === 'email' || el.type === 'email') return true;
    var n = (el.name || '').toLowerCase(), id = (el.id || '').toLowerCase();
    return n.indexOf('email') > -1 || id.indexOf('email') > -1;
  }

  function isPanField(el) {
    if (!el || el.tagName !== 'INPUT') return false;
    if (el.dataset.validate === 'pan') return true;
    var n = (el.name || '').toLowerCase(), id = (el.id || '').toLowerCase();
    return (n === 'pan' || n === 'custpan' || n.indexOf('panno') > -1 || id === 'pan' || id === 'custpan' || id.indexOf('panno') > -1) &&
           n.indexOf('company') === -1 && n.indexOf('panel') === -1;
  }

  function isGstinField(el) {
    if (!el || el.tagName !== 'INPUT') return false;
    if (el.dataset.validate === 'gstin') return true;
    var n = (el.name || '').toLowerCase(), id = (el.id || '').toLowerCase();
    return n.indexOf('gstin') > -1 || id.indexOf('gstin') > -1 || n === 'transporterid' || id === 'transporterid';
  }

  function isPincodeField(el) {
    if (!el || el.tagName !== 'INPUT') return false;
    if (el.dataset.validate === 'pincode') return true;
    var n = (el.name || '').toLowerCase(), id = (el.id || '').toLowerCase();
    return (n.indexOf('pincode') > -1 || id.indexOf('pincode') > -1 || n.indexOf('postalcode') > -1) &&
           n.indexOf('spinning') === -1;
  }

  function isStateField(el) {
    if (!el || el.tagName !== 'INPUT') return false;
    if (el.dataset.combobox === 'state') return true;
    var n = (el.name || '').toLowerCase(), id = (el.id || '').toLowerCase();
    return (n.indexOf('state') > -1 || id.indexOf('state') > -1) &&
           n.indexOf('statement') === -1 && n.indexOf('status') === -1;
  }

  function isCityField(el) {
    if (!el || el.tagName !== 'INPUT') return false;
    if (el.dataset.combobox === 'off') return false; // explicit opt-out: plain text input, no suggestions overlay
    if (el.dataset.combobox === 'city') return true;
    var n = (el.name || '').toLowerCase(), id = (el.id || '').toLowerCase();
    return (n.indexOf('city') > -1 || id.indexOf('city') > -1 || n.indexOf('place') > -1 || id.indexOf('place') > -1) &&
           n.indexOf('capacity') === -1 && n.indexOf('velocity') === -1;
  }

  // -------------------------------------------------------------
  // 3. REAL-TIME INPUT RESTRICTIONS & FORMATTING
  // -------------------------------------------------------------
  function bindRealtimeValidation(el) {
    if (el.__validatedBound) return;
    el.__validatedBound = true;

    // A. PHONE NUMBER: exactly 10 digits only
    if (isPhoneField(el)) {
      el.setAttribute('maxlength', '10');
      el.setAttribute('inputmode', 'numeric');
      el.setAttribute('pattern', '[0-9]{10}');

      el.addEventListener('keydown', function (e) {
        // Allow control and navigation keys
        if (e.key === 'Backspace' || e.key === 'Delete' || e.key === 'Tab' || e.key === 'Escape' ||
            e.key === 'Enter' || e.key === 'ArrowLeft' || e.key === 'ArrowRight' || e.key === 'ArrowUp' ||
            e.key === 'ArrowDown' || e.key === 'Home' || e.key === 'End' ||
            (e.ctrlKey || e.metaKey)) {
          return;
        }
        // Block everything that is not 0-9
        if (!/^[0-9]$/.test(e.key)) {
          e.preventDefault();
        }
      });

      el.addEventListener('input', function () {
        var clean = this.value.replace(/\D/g, '').slice(0, 10);
        if (this.value !== clean) this.value = clean;
        validateField(this, false);
      });

      el.addEventListener('blur', function () {
        validateField(this, true);
      });
    }

    // B. PAN NUMBER: uppercase, max 10, 5 letters + 4 digits + 1 letter
    else if (isPanField(el)) {
      el.setAttribute('maxlength', '10');
      el.setAttribute('autocapitalize', 'characters');
      el.setAttribute('spellcheck', 'false');

      el.addEventListener('input', function () {
        var sel = this.selectionStart;
        var clean = this.value.toUpperCase().replace(/[^A-Z0-9]/g, '').slice(0, 10);
        if (this.value !== clean) {
          this.value = clean;
          try { this.setSelectionRange(sel, sel); } catch (_) {}
        }
        validateField(this, false);
      });

      el.addEventListener('blur', function () {
        validateField(this, true);
      });
    }

    // C. GSTIN: uppercase, max 15, alphanumeric
    else if (isGstinField(el)) {
      el.setAttribute('maxlength', '15');
      el.setAttribute('autocapitalize', 'characters');
      el.setAttribute('spellcheck', 'false');

      el.addEventListener('input', function () {
        var sel = this.selectionStart;
        var clean = this.value.toUpperCase().replace(/[^A-Z0-9]/g, '').slice(0, 15);
        if (this.value !== clean) {
          this.value = clean;
          try { this.setSelectionRange(sel, sel); } catch (_) {}
        }
        validateField(this, false);
      });

      el.addEventListener('blur', function () {
        validateField(this, true);
      });
    }

    // D. PIN CODE: exactly 6 digits only
    else if (isPincodeField(el)) {
      el.setAttribute('maxlength', '6');
      el.setAttribute('inputmode', 'numeric');

      el.addEventListener('keydown', function (e) {
        if (e.key === 'Backspace' || e.key === 'Delete' || e.key === 'Tab' || e.key === 'Escape' ||
            e.key === 'Enter' || e.key === 'ArrowLeft' || e.key === 'ArrowRight' || e.key === 'ArrowUp' ||
            e.key === 'ArrowDown' || e.key === 'Home' || e.key === 'End' ||
            (e.ctrlKey || e.metaKey)) {
          return;
        }
        if (!/^[0-9]$/.test(e.key)) {
          e.preventDefault();
        }
      });

      el.addEventListener('input', function () {
        var clean = this.value.replace(/\D/g, '').slice(0, 6);
        if (this.value !== clean) this.value = clean;
        validateField(this, false);
      });

      el.addEventListener('blur', function () {
        validateField(this, true);
      });
    }

    // E. EMAIL: format check
    else if (isEmailField(el)) {
      el.addEventListener('input', function () {
        if (el.classList.contains('is-invalid')) {
          validateField(this, false);
        }
      });
      el.addEventListener('blur', function () {
        validateField(this, true);
      });
    }

    // F. General Required Fields: clear is-invalid once filled
    else {
      el.addEventListener('input', function () {
        if (el.classList.contains('is-invalid')) {
          validateField(this, false);
        }
      });
      el.addEventListener('change', function () {
        if (el.classList.contains('is-invalid')) {
          validateField(this, false);
        }
      });
    }
  }

  // -------------------------------------------------------------
  // 4. FIELD VALIDATION LOGIC & ERROR DISPLAY
  // -------------------------------------------------------------
  function getFieldLabel(el) {
    if (el.dataset.label) return el.dataset.label;
    var id = el.id;
    if (id) {
      var lbl = document.querySelector('label[for="' + id + '"]');
      if (lbl) return lbl.textContent.replace(/[*:]/g, '').trim();
    }
    var parent = el.closest('.col-12, .col-lg-6, .col-md-6, .col-6, .col-4, .col-3, .col-2, .col-7, .col-8, .col, .mb-3, .form-group');
    if (parent) {
      var pLbl = parent.querySelector('label.form-label, label');
      if (pLbl) return pLbl.textContent.replace(/[*:]/g, '').trim();
    }
    return el.name || 'Field';
  }

  function validateField(el, showErrors) {
    if (!el || el.disabled || el.type === 'hidden' || el.readOnly) return { valid: true };

    var val = (el.value || '').trim();
    var isReq = el.required || el.hasAttribute('required');
    var label = getFieldLabel(el);
    var err = null;

    // Check Required
    if (isReq && val === '') {
      err = label + ' is a required field';
    }
    // Check Phone: exactly 10 digits
    else if (isPhoneField(el)) {
      if (val !== '' && !/^\d{10}$/.test(val)) {
        err = label + ' must be exactly 10 digits (numbers only)';
      }
    }
    // Check Email: standard pattern
    else if (isEmailField(el)) {
      if (val !== '' && !/^[a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}$/.test(val)) {
        err = 'Please enter a valid email address (e.g. name@company.com)';
      }
    }
    // Check PAN: 5 letters + 4 digits + 1 letter
    else if (isPanField(el)) {
      if (val !== '' && !/^[A-Z]{5}[0-9]{4}[A-Z]{1}$/.test(val)) {
        err = 'Invalid PAN format. PAN must be 10 characters (e.g. ABCDE1234F: 5 letters, 4 digits, 1 letter)';
      }
    }
    // Check GSTIN: 15-char format or URP
    else if (isGstinField(el)) {
      if (val !== '' && val !== 'URP' && !/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z]{1}[1-9A-Z]{1}Z[0-9A-Z]{1}$/.test(val)) {
        err = 'Invalid GSTIN format. GSTIN must be 15 characters (e.g. 33AAAAA0000A1Z5)';
      }
    }
    // Check PIN Code: exactly 6 digits
    else if (isPincodeField(el)) {
      if (val !== '' && !/^\d{6}$/.test(val)) {
        err = label + ' must be exactly 6 digits';
      }
    }
    // Check State: must match a known state from the list
    else if (el.dataset.combobox === 'state') {
      if (val !== '' && ALL_STATES.indexOf(val) === -1) {
        err = 'Please select a valid ' + label + ' from the list';
      }
    }
    // Check Integer Quantity Fields
    else if (el.type === 'number' && (el.name.indexOf('qty') > -1 || el.name.indexOf('quantity') > -1 || el.step === '1')) {
      if (val !== '' && (!/^\d+$/.test(val) || parseInt(val, 10) < 0)) {
        err = label + ' must be a whole number (no decimals)';
      }
    }
    // Check Date Fields: must be a real, parseable date
    else if (el.type === 'date') {
      if (val !== '' && isNaN(Date.parse(val))) {
        err = label + ' is not a valid date';
      }
    }

    // Check any other numeric qty/quantity-named input is actually > 0 when a value is present,
    // even without step="1" (e.g. weight-based qty). Skipped when the field sets its own min
    // attribute (e.g. a partial-receive line legitimately allows 0) so existing behavior is kept.
    if (!err && el.type === 'number' && val !== '' && !el.hasAttribute('min') &&
        (el.name.indexOf('qty') > -1 || el.name.indexOf('quantity') > -1)) {
      var qv = parseFloat(val);
      if (!isNaN(qv) && qv <= 0) {
        err = label + ' must be greater than zero';
      }
    }

    // Check numeric min/max attributes (e.g. a quantity capped to an available/fetched balance).
    // Applies after the field-specific checks above so a format error still takes priority.
    if (!err && el.type === 'number' && val !== '' && !isNaN(parseFloat(val))) {
      var numVal = parseFloat(val);
      if (el.hasAttribute('max') && el.getAttribute('max') !== '') {
        var maxVal = parseFloat(el.getAttribute('max'));
        if (!isNaN(maxVal) && numVal > maxVal) err = el.title || (label + ' cannot be greater than ' + maxVal);
      }
      if (!err && el.hasAttribute('min') && el.getAttribute('min') !== '') {
        var minVal = parseFloat(el.getAttribute('min'));
        if (!isNaN(minVal) && numVal < minVal) err = el.title || (label + ' cannot be less than ' + minVal);
      }
    }

    if (err) {
      if (showErrors) {
        showFieldError(el, err);
      }
      return { valid: false, error: err };
    } else {
      clearFieldError(el);
      return { valid: true };
    }
  }

  function showFieldError(el, msg) {
    el.classList.add('is-invalid');
    var parent = el.closest('.col-12, .col-lg-6, .col-md-6, .col-6, .col-4, .col-3, .col-2, .col-7, .col-8, .col, .mb-3, .form-group') || el.parentNode;
    var errEl = parent.querySelector('.pp-field-error');
    if (!errEl) {
      errEl = document.createElement('div');
      errEl.className = 'pp-field-error';
      parent.appendChild(errEl);
    }
    errEl.innerHTML = '<i class="fa-solid fa-circle-exclamation" style="font-size:11px"></i> ' + msg;
    errEl.style.display = 'flex';
  }

  function clearFieldError(el) {
    el.classList.remove('is-invalid');
    var parent = el.closest('.col-12, .col-lg-6, .col-md-6, .col-6, .col-4, .col-3, .col-2, .col-7, .col-8, .col, .mb-3, .form-group') || el.parentNode;
    if (parent) {
      var errEl = parent.querySelector('.pp-field-error');
      if (errEl) errEl.style.display = 'none';
    }
  }

  // -------------------------------------------------------------
  // 5. SEARCHABLE COMBOBOX FOR STATE AND CITY
  // -------------------------------------------------------------
  var activeCombobox = null;

  function closeCombobox() {
    if (!activeCombobox) return;
    if (activeCombobox.panel && activeCombobox.panel.parentNode) {
      activeCombobox.panel.parentNode.removeChild(activeCombobox.panel);
    }
    if (activeCombobox.input) {
      activeCombobox.input.classList.remove('is-combobox-open');
    }
    activeCombobox = null;
  }

  function positionCombobox(input, panel) {
    var r = input.getBoundingClientRect();
    var below = window.innerHeight - r.bottom;
    var margin = 12;
    var width = Math.min(Math.max(r.width, 220), window.innerWidth - margin * 2);
    panel.style.width = width + 'px';
    var left = r.left;
    if (left + width > window.innerWidth - margin) left = window.innerWidth - margin - width;
    if (left < margin) left = margin;
    panel.style.left = left + 'px';
    panel.style.maxHeight = '';
    var h = 260;
    if (below < h + 12 && r.top > below) {
      panel.style.maxHeight = Math.min(260, r.top - 12) + 'px';
      panel.style.top = 'auto';
      panel.style.bottom = (window.innerHeight - r.top + 4) + 'px';
    } else {
      panel.style.maxHeight = Math.min(260, below - 12) + 'px';
      panel.style.top = (r.bottom + 4) + 'px';
      panel.style.bottom = 'auto';
    }
  }

  function highlightMatch(text, query) {
    if (!query) return document.createTextNode(text);
    var idx = text.toLowerCase().indexOf(query.toLowerCase());
    if (idx < 0) return document.createTextNode(text);
    var frag = document.createDocumentFragment();
    if (idx > 0) frag.appendChild(document.createTextNode(text.slice(0, idx)));
    var span = document.createElement('span');
    span.className = 'pp-hl';
    span.style.fontWeight = '700';
    span.style.color = 'var(--pp-orange, #ea580c)';
    span.textContent = text.slice(idx, idx + query.length);
    frag.appendChild(span);
    if (idx + query.length < text.length) {
      frag.appendChild(document.createTextNode(text.slice(idx + query.length)));
    }
    return frag;
  }

  function findRelatedStateInput(cityInput) {
    var form = cityInput.form || cityInput.closest('form');
    if (!form) return null;
    var name = cityInput.name || cityInput.id || '';
    if (name.indexOf('Ship') > -1) {
      return form.querySelector('[name*="ShipState" i], [name*="ship_state" i], #custShipState');
    }
    if (name.indexOf('from') > -1) {
      return form.querySelector('[name="fromState"], [name="from_state"]');
    }
    if (name.indexOf('to') > -1) {
      return form.querySelector('[name="toState"], [name="to_state"]');
    }
    return form.querySelector('[name="custState"], [name="state"], #custState');
  }

  function findRelatedCityInput(stateInput) {
    var form = stateInput.form || stateInput.closest('form');
    if (!form) return null;
    var name = stateInput.name || stateInput.id || '';
    if (name.indexOf('Ship') > -1) {
      return form.querySelector('[name*="ShipCity" i], [name*="ship_city" i], #custShipCity');
    }
    if (name.indexOf('from') > -1) {
      return form.querySelector('[name="fromPlace"], [name="fromCity"]');
    }
    if (name.indexOf('to') > -1) {
      return form.querySelector('[name="toPlace"], [name="toCity"]');
    }
    return form.querySelector('[name="custCity"], [name="city"], #custCity');
  }

  function openCombobox(input, type) {
    if (input.readOnly || input.disabled) return;
    if (activeCombobox && activeCombobox.input === input) {
      renderComboboxItems();
      return;
    }
    closeCombobox();

    var panel = document.createElement('div');
    panel.className = 'pp-combobox-panel';
    document.body.appendChild(panel);

    activeCombobox = {
      input: input,
      type: type,
      panel: panel,
      items: [],
      activeIndex: -1
    };

    input.classList.add('is-combobox-open');
    positionCombobox(input, panel);
    renderComboboxItems();
  }

  function renderComboboxItems() {
    if (!activeCombobox) return;
    var input = activeCombobox.input;
    var type = activeCombobox.type;
    var panel = activeCombobox.panel;
    var query = (input.value || '').trim().toLowerCase();

    var options = [];

    if (type === 'state') {
      options = ALL_STATES.filter(function (st) {
        return !query || st.toLowerCase().indexOf(query) > -1;
      });
    } else {
      // City combobox
      var relatedStateInput = findRelatedStateInput(input);
      var selectedState = relatedStateInput ? (relatedStateInput.value || '').trim() : '';

      var stateObj = selectedState ? STATES_DATA.find(function (s) {
        return s.state.toLowerCase() === selectedState.toLowerCase();
      }) : null;

      if (stateObj) {
        // Prioritize or show cities in that state
        options = stateObj.cities.filter(function (ct) {
          return !query || ct.toLowerCase().indexOf(query) > -1;
        }).map(function (ct) {
          return { city: ct, state: stateObj.state };
        });
        // If query doesn't match in this state, search all other cities as well
        if (options.length === 0 && query) {
          STATES_DATA.forEach(function (s) {
            s.cities.forEach(function (c) {
              if (c.toLowerCase().indexOf(query) > -1) {
                options.push({ city: c, state: s.state });
              }
            });
          });
        }
      } else {
        // No state selected yet: search all cities across India
        STATES_DATA.forEach(function (s) {
          s.cities.forEach(function (c) {
            if (!query || c.toLowerCase().indexOf(query) > -1) {
              options.push({ city: c, state: s.state });
            }
          });
        });
        // Limit unfiltered list to top 40 for speed
        if (!query && options.length > 40) options = options.slice(0, 40);
      }
    }

    panel.innerHTML = '';
    activeCombobox.items = options;
    activeCombobox.activeIndex = -1;

    if (options.length === 0) {
      var empty = document.createElement('div');
      empty.className = 'pp-combobox-empty';
      empty.textContent = 'No matching ' + type + ' found';
      panel.appendChild(empty);
      return;
    }

    options.forEach(function (opt, idx) {
      var item = document.createElement('div');
      item.className = 'pp-combobox-item';
      item.dataset.index = idx;

      var text = '', subText = '';
      if (typeof opt === 'string') {
        text = opt;
      } else {
        text = opt.city;
        subText = opt.state;
      }

      var textSpan = document.createElement('span');
      textSpan.appendChild(highlightMatch(text, query));
      item.appendChild(textSpan);

      if (subText) {
        var subSpan = document.createElement('span');
        subSpan.className = 'pp-sub';
        subSpan.textContent = subText;
        item.appendChild(subSpan);
      }

      item.addEventListener('mousedown', function (e) {
        e.preventDefault(); // prevent blur
        selectComboboxOption(opt);
      });

      panel.appendChild(item);
    });

    positionCombobox(input, panel);
  }

  function selectComboboxOption(opt) {
    if (!activeCombobox) return;
    var input = activeCombobox.input;
    var type = activeCombobox.type;

    var val = typeof opt === 'string' ? opt : (opt.city || opt.state || opt);
    // Strip trailing state note like "City (State)" if present
    var cleanVal = val.replace(/\s*\(.*\)$/, '').trim();
    input.value = cleanVal;
    input.dispatchEvent(new Event('input', { bubbles: true }));
    input.dispatchEvent(new Event('change', { bubbles: true }));

    // Cross-link state and city
    if (type === 'city') {
      var state = (typeof opt === 'object' && opt.state) ? opt.state : CITY_TO_STATE_MAP[cleanVal.toLowerCase()];
      if (state) {
        var stInput = findRelatedStateInput(input);
        if (stInput) {
          stInput.value = state;
          stInput.dispatchEvent(new Event('input', { bubbles: true }));
          stInput.dispatchEvent(new Event('change', { bubbles: true }));
          clearFieldError(stInput);
        }
      }
    } else if (type === 'state') {
      var ctInput = findRelatedCityInput(input);
      if (ctInput && !ctInput.value) {
        // focus city input after picking state for streamlined entry
        setTimeout(function () { ctInput.focus(); }, 50);
      }
    }

    clearFieldError(input);
    closeCombobox();
  }

  function setupCombobox(el, type) {
    if (el.__comboboxBound) return;
    el.__comboboxBound = true;
    el.setAttribute('autocomplete', 'off');

    el.addEventListener('focus', function () {
      openCombobox(el, type);
    });

    el.addEventListener('click', function () {
      openCombobox(el, type);
    });

    el.addEventListener('input', function () {
      if (!activeCombobox || activeCombobox.input !== el) {
        openCombobox(el, type);
      } else {
        renderComboboxItems();
      }
    });

    el.addEventListener('keydown', function (e) {
      if (!activeCombobox || activeCombobox.input !== el) {
        if (e.key === 'ArrowDown' || e.key === 'Enter') {
          openCombobox(el, type);
          e.preventDefault();
        }
        return;
      }

      var items = activeCombobox.panel.querySelectorAll('.pp-combobox-item');
      if (!items.length) return;

      if (e.key === 'ArrowDown') {
        e.preventDefault();
        activeCombobox.activeIndex = Math.min(activeCombobox.activeIndex + 1, items.length - 1);
        updateActiveItem(items);
      } else if (e.key === 'ArrowUp') {
        e.preventDefault();
        activeCombobox.activeIndex = Math.max(activeCombobox.activeIndex - 1, 0);
        updateActiveItem(items);
      } else if (e.key === 'Enter') {
        if (activeCombobox.activeIndex >= 0 && activeCombobox.activeIndex < activeCombobox.items.length) {
          e.preventDefault();
          selectComboboxOption(activeCombobox.items[activeCombobox.activeIndex]);
        }
      } else if (e.key === 'Escape') {
        e.preventDefault();
        closeCombobox();
      }
    });

    el.addEventListener('blur', function () {
      setTimeout(function () {
        if (activeCombobox && activeCombobox.input === el) {
          closeCombobox();
        }
      }, 200);

      if (type === 'city') {
        var trimmed = (el.value || '').trim();
        var mappedState = CITY_TO_STATE_MAP[trimmed.toLowerCase()];
        if (mappedState) {
          var relSt = findRelatedStateInput(el);
          if (relSt && !relSt.value) {
            relSt.value = mappedState;
            relSt.dispatchEvent(new Event('input', { bubbles: true }));
            relSt.dispatchEvent(new Event('change', { bubbles: true }));
            clearFieldError(relSt);
          }
        }
      } else if (type === 'state') {
        validateField(el, true);
      }
    });
  }

  function updateActiveItem(items) {
    items.forEach(function (it, idx) {
      if (idx === activeCombobox.activeIndex) {
        it.classList.add('is-active');
        it.scrollIntoView({ block: 'nearest' });
      } else {
        it.classList.remove('is-active');
      }
    });
  }

  // Close combobox on outside click or scroll
  document.addEventListener('click', function (e) {
    if (activeCombobox && !activeCombobox.panel.contains(e.target) && e.target !== activeCombobox.input) {
      closeCombobox();
    }
  });

  window.addEventListener('resize', function () {
    if (activeCombobox) positionCombobox(activeCombobox.input, activeCombobox.panel);
  });

  window.addEventListener('scroll', function (e) {
    if (activeCombobox && !activeCombobox.panel.contains(e.target)) {
      positionCombobox(activeCombobox.input, activeCombobox.panel);
    }
  }, true);

  // -------------------------------------------------------------
  // 6. FORM SUBMISSION GATEKEEPER
  // -------------------------------------------------------------
  function setupFormValidation(form) {
    if (form.__validateGatekeeperBound) return;
    form.__validateGatekeeperBound = true;

    // Remove default browser tooltips
    form.setAttribute('novalidate', 'true');

    form.addEventListener('submit', function (e) {
      var inputs = form.querySelectorAll('input, select, textarea');
      var firstInvalid = null;
      var errors = [];

      Array.prototype.forEach.call(inputs, function (inp) {
        var res = validateField(inp, true);
        if (!res.valid) {
          if (!firstInvalid) firstInvalid = inp;
          errors.push(res.error);
        }
      });

      // Special customer closing balance vs opening balance check
      var openBal = form.querySelector('[name="custOpeningBalance"]');
      var closeBal = form.querySelector('[name="custClosingBalance"]');
      if (openBal && closeBal && closeBal.value.trim() !== '') {
        var oV = parseFloat(openBal.value.trim()) || 0;
        var cV = parseFloat(closeBal.value.trim()) || 0;
        if (cV > oV) {
          var balErr = 'Closing balance cannot be greater than Opening balance';
          showFieldError(closeBal, balErr);
          if (!firstInvalid) firstInvalid = closeBal;
          errors.push(balErr);
        }
      }

      if (errors.length > 0) {
        e.preventDefault();
        e.stopImmediatePropagation();

        // Update form top error banner
        var errBox = form.querySelector('#customerFormError, #empFormError, #ewbFormError, .pp-flash-error');
        if (!errBox) {
          errBox = form.querySelector('.pp-form-error-banner');
          if (!errBox) {
            errBox = document.createElement('div');
            errBox.className = 'pp-flash pp-flash-error pp-form-error-banner';
            errBox.style.marginBottom = '14px';
            form.insertBefore(errBox, form.firstChild);
          }
        }

        errBox.textContent = errors[0];
        errBox.style.display = '';
        errBox.scrollIntoView({ behavior: 'smooth', block: 'center' });

        if (firstInvalid) {
          firstInvalid.focus();
        }
        return false;
      } else {
        var topBox = form.querySelector('#customerFormError, #empFormError, #ewbFormError, .pp-form-error-banner');
        if (topBox) topBox.style.display = 'none';
      }
    }, true); // capture phase to intercept before form action
  }

  // -------------------------------------------------------------
  // 7. INITIALIZATION & DYNAMIC SCANNER
  // -------------------------------------------------------------
  function highlightMandatoryAsterisks() {
    var labels = document.querySelectorAll('label, .form-label');
    for (var l = 0; l < labels.length; l++) {
      var lbl = labels[l];
      if (lbl.dataset.reqMarked) continue;

      var walker = document.createTreeWalker(lbl, NodeFilter.SHOW_TEXT, null, false);
      var node;
      var toReplace = [];
      while ((node = walker.nextNode())) {
        if (node.nodeValue && node.nodeValue.indexOf('*') !== -1) {
          if (!node.parentElement || !node.parentElement.classList.contains('req-star')) {
            toReplace.push(node);
          }
        }
      }
      for (var r = 0; r < toReplace.length; r++) {
        var textNode = toReplace[r];
        var val = textNode.nodeValue;
        var frag = document.createDocumentFragment();
        var parts = val.split('*');
        for (var i = 0; i < parts.length; i++) {
          if (parts[i]) frag.appendChild(document.createTextNode(parts[i]));
          if (i < parts.length - 1) {
            var span = document.createElement('span');
            span.className = 'req-star text-danger';
            span.style.color = '#F87171';
            span.style.fontWeight = '600';
            span.style.marginLeft = '2px';
            span.textContent = '*';
            frag.appendChild(span);
          }
        }
        if (textNode.parentNode) {
          textNode.parentNode.replaceChild(frag, textNode);
        }
      }
      lbl.dataset.reqMarked = 'true';
    }

    // Also check required inputs/selects to ensure their labels display the red asterisk
    var requiredControls = document.querySelectorAll('input[required], select[required], textarea[required]');
    for (var c = 0; c < requiredControls.length; c++) {
      var ctrl = requiredControls[c];
      var id = ctrl.id;
      var ctrlLbl = (id ? document.querySelector('label[for="' + id + '"]') : null) ||
                    (ctrl.closest ? ctrl.closest('.col-12, .col-6, .col-4, .col-3, .col-2, .col-5, .col-md-6, .col-md-4, .col-md-3, div')?.querySelector('label, .form-label') : null);
      if (ctrlLbl && !ctrlLbl.textContent.includes('*')) {
        var reqSpan = document.createElement('span');
        reqSpan.className = 'req-star text-danger';
        reqSpan.style.color = '#F87171';
        reqSpan.style.fontWeight = '600';
        reqSpan.style.marginLeft = '2px';
        reqSpan.textContent = ' *';
        ctrlLbl.appendChild(reqSpan);
        ctrlLbl.dataset.reqMarked = 'true';
      }
    }
  }

  function scanAndInit() {
    // Scan all forms
    document.querySelectorAll('form').forEach(setupFormValidation);

    // Scan all inputs
    document.querySelectorAll('input, select, textarea').forEach(function (el) {
      bindRealtimeValidation(el);

      if (isStateField(el)) {
        setupCombobox(el, 'state');
      } else if (isCityField(el)) {
        setupCombobox(el, 'city');
      }
    });

    // Highlight all mandatory asterisks in red
    highlightMandatoryAsterisks();
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', scanAndInit);
  } else {
    scanAndInit();
  }

  // Observer for dynamically added forms/inputs
  var observer = new MutationObserver(function (mutations) {
    var hasNodes = mutations.some(function (m) { return m.addedNodes.length > 0; });
    if (hasNodes) scanAndInit();
  });
  observer.observe(document.body || document.documentElement, { childList: true, subtree: true });

  // Expose API globally
  window.PPValidator = {
    validateField: validateField,
    scanAndInit: scanAndInit,
    showFieldError: showFieldError,
    clearFieldError: clearFieldError,
    STATES_DATA: STATES_DATA,
    ALL_STATES: ALL_STATES
  };
})();
