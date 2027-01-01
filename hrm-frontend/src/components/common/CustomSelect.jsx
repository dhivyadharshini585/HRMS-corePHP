import React, { useState, useRef, useEffect } from 'react';
import ReactDOM from 'react-dom';

const CustomSelect = ({
  children,
  value,
  onChange,
  name,
  disabled,
  required,
  className,
  style,
  placeholder,
  searchable = false,
  searchPlaceholder = 'Search...',
  noMatchesText = 'No matching options found',
}) => {
  const [isOpen, setIsOpen] = useState(false);
  const [searchQuery, setSearchQuery] = useState('');
  const [dropdownPosition, setDropdownPosition] = useState({ top: 0, left: 0, width: 0 });
  const dropdownRef = useRef(null);
  const menuRef = useRef(null);
  const searchInputRef = useRef(null);

  useEffect(() => {
    if (isOpen && dropdownRef.current) {
      const rect = dropdownRef.current.getBoundingClientRect();
      // Position it exactly below the trigger, accounting for scroll
      setDropdownPosition({
        top: rect.bottom + 4, // 4px gap
        left: rect.left,
        width: rect.width
      });
      if (searchable) {
        setTimeout(() => searchInputRef.current?.focus(), 0);
      }
    } else if (!isOpen && searchQuery !== '') {
      setSearchQuery('');
    }
  }, [isOpen, searchable]);

  useEffect(() => {
    const handleClickOutside = (event) => {
      const isOutsideTrigger = dropdownRef.current && !dropdownRef.current.contains(event.target);
      const isOutsideMenu = menuRef.current && !menuRef.current.contains(event.target);
      
      if (isOutsideTrigger && isOutsideMenu) {
        setIsOpen(false);
      }
    };
    document.addEventListener("mousedown", handleClickOutside);
    return () => document.removeEventListener("mousedown", handleClickOutside);
  }, []);

  const extractOptions = (nodes) => {
    let opts = [];
    React.Children.forEach(nodes, child => {
      if (!child) return;
      if (child.type === 'option') {
        opts.push({
          value: child.props.value,
          label: child.props.children,
          disabled: child.props.disabled
        });
      } else if (child.props && child.props.children) {
        opts = opts.concat(extractOptions(child.props.children));
      }
    });
    return opts;
  };

  const getOptionText = (label) => {
    if (Array.isArray(label)) {
      return label.map((part) => getOptionText(part)).join('');
    }
    if (label === null || label === undefined || typeof label === 'boolean') return '';
    if (typeof label === 'object' && label.props?.children !== undefined) {
      return getOptionText(label.props.children);
    }
    return String(label);
  };

  const options = extractOptions(children);
  const selectedOption = options.find(opt => String(opt.value) === String(value));
  const normalizedQuery = searchQuery.trim().toLowerCase();
  const filteredOptions = searchable && normalizedQuery !== ''
    ? options.filter((opt) => {
        const labelText = getOptionText(opt.label).toLowerCase();
        const valText = String(opt.value ?? '').toLowerCase();
        return labelText.includes(normalizedQuery) || valText.includes(normalizedQuery);
      })
    : options;

  const handleSelect = (opt) => {
    if (opt.disabled) return;
    if (onChange) {
      // Create a synthetic event object to match native onChange signature
      onChange({
        target: { name, value: opt.value }
      });
    }
    setIsOpen(false);
  };

  return (
    <div className={`custom-dropdown-container ${className || ''}`} ref={dropdownRef} style={{ position: 'relative', width: '100%', ...style }}>
      <div 
        className={`form-control ${disabled ? 'disabled' : ''}`}
        style={{ 
          display: 'flex', justifyContent: 'space-between', alignItems: 'center', 
          cursor: disabled ? 'not-allowed' : 'pointer', 
          border: isOpen ? '1px solid var(--brand-teal, #0FA6A6)' : '1px solid var(--border-color, #DCE6EC)',
          boxShadow: isOpen ? '0 0 0 3px rgba(15, 166, 166, 0.18)' : 'none',
          backgroundColor: disabled ? '#F1F5F9' : '#FFFFFF', 
          color: disabled ? '#94A3B8' : 'var(--text-primary, #18324B)', 
          padding: '0.375rem 0.75rem',
          minHeight: '38px',
          borderRadius: 'var(--radius-md, 14px)',
          transition: 'border-color 0.2s, box-shadow 0.2s'
        }}
        onClick={() => !disabled && setIsOpen(!isOpen)}
        tabIndex={disabled ? -1 : 0}
        onKeyDown={(e) => {
          if (disabled) return;
          if (e.key === 'Enter' || e.key === ' ') {
            e.preventDefault();
            setIsOpen(!isOpen);
          } else if (e.key === 'Escape') {
            setIsOpen(false);
          }
        }}
      >
        <span style={{ overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' }}>
          {selectedOption ? selectedOption.label : (placeholder || 'Select...')}
        </span>
        <span style={{ transform: isOpen ? 'rotate(180deg)' : 'none', transition: 'transform 0.2s', fontSize: '0.8rem', opacity: 0.85, color: 'var(--brand-teal, #0FA6A6)' }}>▼</span>
      </div>
      
      {isOpen && ReactDOM.createPortal(
        <div 
          ref={menuRef}
          style={{
          position: 'fixed', 
          top: dropdownPosition.top, 
          left: dropdownPosition.left, 
          width: dropdownPosition.width,
          zIndex: 9999,
          backgroundColor: '#FFFFFF', border: '1px solid var(--border-color, #DCE6EC)', borderRadius: '10px',
          boxShadow: '0 8px 20px -2px rgba(18, 52, 90, 0.14)',
          maxHeight: '250px', overflowY: 'auto'
        }}>
          {searchable && options.length > 0 && (
            <div
              style={{
                position: 'sticky',
                top: 0,
                backgroundColor: '#FFFFFF',
                padding: '0.4rem 0.5rem',
                borderBottom: '1px solid var(--border-color, #DCE6EC)',
                display: 'flex',
                alignItems: 'center',
                gap: '0.35rem',
                zIndex: 1,
              }}
              onClick={(e) => e.stopPropagation()}
            >
              <input
                ref={searchInputRef}
                type="text"
                value={searchQuery}
                onChange={(e) => setSearchQuery(e.target.value)}
                placeholder={searchPlaceholder}
                aria-label={searchPlaceholder}
                style={{
                  width: '100%',
                  padding: '0.35rem 0.5rem',
                  fontSize: '0.85rem',
                  border: '1px solid var(--border-color, #DCE6EC)',
                  borderRadius: '6px',
                  outline: 'none',
                }}
              />
              {searchQuery && (
                <button
                  type="button"
                  aria-label="Clear search"
                  onClick={() => {
                    setSearchQuery('');
                    searchInputRef.current?.focus();
                  }}
                  style={{
                    border: 'none',
                    background: 'transparent',
                    color: '#64748B',
                    cursor: 'pointer',
                    fontSize: '0.9rem',
                    padding: '0.15rem 0.35rem',
                  }}
                >
                  ✕
                </button>
              )}
            </div>
          )}
          {options.length === 0 ? (
            <div style={{ padding: '0.5rem 0.75rem', color: '#64748B', fontSize: '0.85rem' }}>No options available</div>
          ) : filteredOptions.length === 0 ? (
            <div style={{ padding: '0.5rem 0.75rem', color: '#64748B', fontSize: '0.85rem' }}>{noMatchesText}</div>
          ) : filteredOptions.map((opt, idx) => (
            <div
              key={idx}
              style={{
                padding: '0.5rem 0.75rem', 
                cursor: opt.disabled ? 'not-allowed' : 'pointer',
                backgroundColor: String(value) === String(opt.value) ? 'var(--brand-teal-light, #E6F6F5)' : 'transparent',
                color: opt.disabled ? '#94A3B8' : (String(value) === String(opt.value) ? 'var(--brand-navy, #12345A)' : 'var(--text-primary, #18324B)'),
                fontWeight: String(value) === String(opt.value) ? 600 : 400,
                fontSize: '0.9rem',
                transition: 'background-color 0.15s'
              }}
              onMouseEnter={(e) => {
                if (!opt.disabled && String(value) !== String(opt.value)) e.currentTarget.style.backgroundColor = '#F4F8FA';
              }}
              onMouseLeave={(e) => {
                if (!opt.disabled && String(value) !== String(opt.value)) e.currentTarget.style.backgroundColor = 'transparent';
              }}
              onClick={() => handleSelect(opt)}
            >
              {opt.label}
            </div>
          ))}
        </div>,
        document.body
      )}
      <input 
        type="text" 
        name={name}
        required={required}
        value={value !== undefined && value !== null ? value : ''} 
        onChange={() => {}} 
        style={{ position: 'absolute', opacity: 0, height: 0, width: 0, pointerEvents: 'none' }} 
        tabIndex={-1}
      />
    </div>
  );
};
export default CustomSelect;
