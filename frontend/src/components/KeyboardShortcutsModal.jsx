import { useState, useEffect } from 'react';
import { Keyboard, ArrowLeft, X, ShoppingCart, Compass } from 'lucide-react';

const GENERAL_NAVIGATION_SHORTCUTS = [
  {
    keys: ['Esc'],
    desc: 'Close popup / Go back',
    descTa: 'பாப்அப் மூட / பின்னாடி போக',
  },
  {
    keys: ['Enter'],
    desc: 'Next field / Submit',
    descTa: 'அடுத்த பாக்ஸ் போக / ஓகே பண்ண',
  },
  {
    keys: ['↑', '↓'],
    desc: 'Move up / down',
    descTa: 'மேலே / கீழே போக',
  },
  {
    keys: ['←', '→'],
    desc: 'Switch tabs / Sideways',
    descTa: 'பக்கத்துல மாற / நகர',
  },
];

const POS_BILLING_SHORTCUTS = [
  {
    keys: ['F2'],
    desc: 'Focus Qty input',
    descTa: 'நேரா Qty பாக்ஸ் போக',
  },
  {
    keys: ['F3'],
    desc: 'Focus Customer input',
    descTa: 'நேரா கஸ்டமர் பாக்ஸ் போக',
  },
  {
    keys: ['F12'],
    desc: 'Proceed to payment / Complete',
    descTa: 'பில் பேமெண்ட் பண்ண',
  },
  {
    keys: ['F6', 'Ctrl + S'],
    desc: 'Save bill / Proceed to pay',
    descTa: 'பில் சேவ் / பேமெண்ட் பண்ண',
  },
  {
    keys: ['Enter'],
    desc: 'Add product / Next field',
    descTa: 'பொருள் சேர்க்க / அடுத்த பாக்ஸ் போக',
  },
  {
    keys: ['Tab'],
    desc: 'Jump to cart table',
    descTa: 'பில் டேபிள் (Qty) போக',
  },
  {
    keys: ['↑', '↓'],
    desc: 'Move rows / items',
    descTa: 'மேலே / கீழே உள்ள பொருளுக்கு போக',
  },
  {
    keys: ['←', '→'],
    desc: 'Switch cell / Customer-Product',
    descTa: 'கஸ்டமர் ↔ பொருள் / பக்கத்து பாக்ஸ் மாற',
  },
  {
    keys: ['Esc'],
    desc: 'Cancel / Return to POS',
    descTa: 'மூட / பொருள் தேட திரும்ப',
  },
];

export function KeyboardShortcutsModal({ isOpen, onClose }) {
  const [lang, setLang] = useState('en'); // 'en' | 'ta'

  // Pressing Escape closes the full-screen view and returns to POS
  useEffect(() => {
    if (!isOpen) return;
    const handleKeyDown = (e) => {
      if (e.key === 'Escape') {
        e.preventDefault();
        onClose();
      }
    };
    window.addEventListener('keydown', handleKeyDown);
    return () => window.removeEventListener('keydown', handleKeyDown);
  }, [isOpen, onClose]);

  if (!isOpen) return null;

  return (
    <div
      role="dialog"
      aria-modal="true"
      className="fixed inset-0 z-50 flex flex-col bg-[#F4F7FC] animate-in fade-in duration-150 select-none overflow-hidden font-sans"
    >
      {/* Top Header Card Container */}
      <div className="w-full px-4 sm:px-8 pt-4 pb-2 shrink-0">
        <header className="flex h-14 w-full items-center justify-between rounded-2xl border border-[#CBD5E1] bg-white px-4 sm:px-6 shadow-sm">
          <div className="flex items-center gap-3">
            <button
              type="button"
              onClick={onClose}
              className="flex h-8 w-8 items-center justify-center rounded-xl border border-[#CBD5E1] bg-white text-[#0B1B45] hover:bg-[#EFF6FF] hover:border-[#2449C6] transition-all cursor-pointer shadow-xs active:scale-95"
              title="Return to POS (Esc)"
            >
              <ArrowLeft size={16} />
            </button>
            <div className="flex items-center gap-2.5">
              <div className="flex h-7 w-7 items-center justify-center rounded-lg bg-[#EFF6FF] text-[#2449C6] border border-[#BFDBFE]">
                <Keyboard size={15} />
              </div>
              <h1 className="text-sm sm:text-base font-extrabold text-[#0B1B45] tracking-tight">
                {lang === 'ta' ? 'கீபோர்ட் ஷார்ட்கட்' : 'Keyboard Shortcuts'}
              </h1>
            </div>
          </div>

          <div className="flex items-center gap-3">
            {/* Language Toggle: Tamil / English */}
            <div className="flex overflow-hidden rounded-xl border border-[#CBD5E1] bg-[#F1F5F9] p-0.5 text-xs font-bold">
              <button
                type="button"
                onClick={() => setLang('ta')}
                className={`px-3 py-1 rounded-lg transition-all ${
                  lang === 'ta'
                    ? 'bg-[#0B1B45] text-white shadow-xs'
                    : 'text-[#475569] hover:text-[#0B1B45]'
                }`}
              >
                தமிழ்
              </button>
              <button
                type="button"
                onClick={() => setLang('en')}
                className={`px-3 py-1 rounded-lg transition-all ${
                  lang === 'en'
                    ? 'bg-[#0B1B45] text-white shadow-xs'
                    : 'text-[#475569] hover:text-[#0B1B45]'
                }`}
              >
                English
              </button>
            </div>

            {/* Close Button */}
            <button
              type="button"
              onClick={onClose}
              className="flex h-8 w-8 items-center justify-center rounded-xl border border-[#CBD5E1] bg-white text-[#64748B] hover:text-[#0B1B45] hover:border-[#2449C6] transition-all cursor-pointer shadow-xs active:scale-95"
              title="Close (Esc)"
            >
              <X size={16} />
            </button>
          </div>
        </header>
      </div>

      {/* Main Content Area */}
      <main className="flex-1 overflow-y-auto px-4 sm:px-8 py-3 w-full flex flex-col justify-between">
        <div className="space-y-6">
          {/* SECTION 1: General Navigation */}
          <div>
            {/* Section Header */}
            <div className="flex items-center gap-2 mb-3 px-1">
              <div className="flex h-5 w-5 items-center justify-center rounded-md bg-[#EFF6FF] text-[#2449C6]">
                <Compass size={14} />
              </div>
              <h2 className="text-xs sm:text-sm font-extrabold text-[#0B1B45] tracking-wide">
                {lang === 'ta' ? 'பொதுவான ஷார்ட்கட்' : 'General Navigation'}
              </h2>
            </div>

            {/* General Navigation Cards */}
            <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
              {GENERAL_NAVIGATION_SHORTCUTS.map((item, idx) => (
                <div
                  key={idx}
                  className="flex items-center gap-3 rounded-2xl border border-[#CBD5E1] bg-white px-3.5 py-3 shadow-2xs hover:border-[#2449C6] hover:shadow-xs transition-all duration-150"
                >
                  <div className="flex items-center gap-1 shrink-0">
                    {item.keys.map((k, kIdx) => (
                      <span key={kIdx} className="flex items-center gap-1">
                        {kIdx > 0 && <span className="text-[#94A3B8] text-xs font-bold">/</span>}
                        <kbd className="inline-flex items-center justify-center min-w-[28px] h-7 px-2 rounded-lg border border-[#CBD5E1] bg-[#F8FAFC] font-mono text-xs font-bold text-[#0B1B45] shadow-3xs">
                          {k}
                        </kbd>
                      </span>
                    ))}
                  </div>
                  <span className="text-xs font-semibold text-[#334155] leading-snug">
                    {lang === 'ta' ? item.descTa : item.desc}
                  </span>
                </div>
              ))}
            </div>
          </div>

          {/* SECTION 2: POS Billing */}
          <div>
            {/* Section Header */}
            <div className="flex items-center gap-2 mb-3 px-1">
              <div className="flex h-5 w-5 items-center justify-center rounded-md bg-[#EFF6FF] text-[#2449C6]">
                <ShoppingCart size={14} />
              </div>
              <h2 className="text-xs sm:text-sm font-extrabold text-[#0B1B45] tracking-wide">
                {lang === 'ta' ? 'POS பில்லிங் ஷார்ட்கட்' : 'POS Billing'}
              </h2>
            </div>

            {/* POS Billing Cards */}
            <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
              {POS_BILLING_SHORTCUTS.map((item, idx) => (
                <div
                  key={idx}
                  className="flex items-center gap-3 rounded-2xl border border-[#CBD5E1] bg-white px-3.5 py-3 shadow-2xs hover:border-[#2449C6] hover:shadow-xs transition-all duration-150"
                >
                  <div className="flex items-center gap-1 shrink-0">
                    {item.keys.map((k, kIdx) => (
                      <span key={kIdx} className="flex items-center gap-1">
                        {kIdx > 0 && <span className="text-[#94A3B8] text-xs font-bold">/</span>}
                        <kbd className="inline-flex items-center justify-center min-w-[28px] h-7 px-2 rounded-lg border border-[#CBD5E1] bg-[#F8FAFC] font-mono text-xs font-bold text-[#0B1B45] shadow-3xs">
                          {k}
                        </kbd>
                      </span>
                    ))}
                  </div>
                  <span className="text-xs font-semibold text-[#334155] leading-snug">
                    {lang === 'ta' ? item.descTa : item.desc}
                  </span>
                </div>
              ))}
            </div>
          </div>
        </div>

        {/* Footer Bar matching Image 4 */}
        <footer className="mt-8 pt-3 border-t border-[#CBD5E1] flex flex-col sm:flex-row items-center justify-between gap-2 text-xs text-[#64748B] shrink-0 pb-3">
          <div className="flex items-center gap-2">
            <span className="font-bold text-[#0B1B45]">AJ Agency</span>
            <span>&bull;</span>
            <span>Distributor Billing &amp; Inventory</span>
          </div>

          <div className="flex items-center gap-4 text-xs font-medium">
            <div className="flex items-center gap-1.5 text-emerald-600 font-bold">
              <span className="h-2 w-2 rounded-full bg-emerald-500 animate-pulse" />
              <span>Online</span>
            </div>
            <div className="flex items-center gap-1 text-[#64748B]">
              {lang === 'ta' ? (
                <>
                  <kbd className="px-1.5 py-0.5 rounded border border-[#CBD5E1] bg-white font-mono text-[10px] text-[#0B1B45]">Esc</kbd>
                  <span>அழுத்தி திரும்பிப் போகலாம்</span>
                </>
              ) : (
                <>
                  <span>Press</span>
                  <kbd className="px-1.5 py-0.5 rounded border border-[#CBD5E1] bg-white font-mono text-[10px] text-[#0B1B45]">Esc</kbd>
                  <span>to return</span>
                </>
              )}
            </div>
          </div>
        </footer>
      </main>
    </div>
  );
}
