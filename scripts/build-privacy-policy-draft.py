"""Generate an offline approval draft. Never writes to WordPress or changes settings.

    python3 scripts/build-privacy-policy-draft.py --out-dir /private/tmp/review
    python3 scripts/build-privacy-policy-draft.py --profile /private/path/owner.json

Keep the optional private JSON file and generated documents outside version
control. The profile uses only seller, postal_address, privacy_email, phone
and shop_email. Without the file the document contains visible placeholders.
Use --no-docx for a standard-library-only HTML, TXT and JSON export.
"""
import argparse
from html import escape
import json
from pathlib import Path
import re

ROOT = Path(__file__).resolve().parents[1]
OUT = ROOT / 'outputs' / 'privacy-policy-2026-12-20'
VERSION = '0.6'
DATE = '20.12.2026'
TITLE = 'Політика конфіденційності'
LABEL = f'Лавка Художника · Проєкт для погодження · v{VERSION} · {DATE}'
FIELDS = {
    'seller': '[ПРОДАВЕЦЬ]',
    'postal_address': '[АДРЕСА МАГАЗИНУ ДЛЯ ЛИСТУВАННЯ]',
    'privacy_email': '[ПОШТА ДЛЯ ЗВЕРНЕНЬ ЩОДО ДАНИХ]',
    'phone': '[ТЕЛЕФОН МАГАЗИНУ]',
    'shop_email': '[ПОШТА ДЛЯ ЗАМОВЛЕНЬ]',
}


def section(heading, *paragraphs):
    return {'heading': heading, 'paragraphs': list(paragraphs)}


def page(title, *sections, internal=False):
    return {'title': title, 'internal': internal, 'sections': list(sections)}


def policy(profile):
    seller = profile['seller']
    address = profile['postal_address']
    phone = profile['phone']
    email = profile['privacy_email']
    shop = profile['shop_email']
    pages = [
        page(
            TITLE,
            section(
                'Хто відповідає за ваші дані',
                f'Продавець і володілець персональних даних інтернет-магазину «Лавка Художника» '
                f'на https://kreul.com.ua/ — {seller}.',
                f'З питань обробки даних пишіть на {email}. Поштова адреса магазину для звернень — '
                f'{address}. Телефон магазину — {phone}.',
            ),
            section(
                'Кабінет і замовлення',
                'Ви надаєте нам ім’я, електронну адресу, телефон, дані одержувача, адресу або '
                'пункт доставки й за потреби коментар. Для гуртових покупок можуть знадобитися '
                'реквізити організації та дані її представника. Якщо замовляєте для іншої людини, '
                'передавайте її дані з її дозволу.',
                'Щоб ви могли увійти в кабінет, повторити покупку або звернутися щодо неї, '
                'ми зберігаємо дані профілю, збережені адреси й історію замовлень. У замовленні '
                'фіксуємо товари, кількість, ціни, знижки, суми, спосіб і стан оплати та доставки.',
            ),
            section(
                'Навіщо ми це робимо',
                'На ваше прохання ми готуємо пропозицію, уточнюємо наявність і погоджуємо умови '
                'до укладення договору. Щоб виконати договір, приймаємо оплату, видаємо або '
                'доставляємо товар, розглядаємо запити про обмін і повернення. Для обов’язкового '
                'обліку та видачі чеків обробляємо відомості, яких вимагає закон.',
                'Ми отримуємо підтвердження платежів і статуси відправлень від платіжних служб '
                'та перевізника. Без даних, потрібних для обраного способу оплати або доставки, '
                'ми не зможемо виконати замовлення цим способом.',
            ),
            section(
                'Повідомлення про покупку',
                'Можемо зателефонувати або надіслати лист щодо вашого замовлення, рахунку, '
                'накладної чи чека. Реєстрація, покупка й запит про знижку не оформлюють '
                'рекламну підписку. Не надсилайте паролів, даних картки чи кодів банку.',
            ),
        ),
        page(
            'Звернення та співпраця',
            section(
                'Написати без реєстрації',
                'На сторінці https://kreul.com.ua/dlia-maistriv/ залиште один контакт на вибір '
                '— електронну адресу або номер телефону — і повідомлення до 600 символів. '
                'Ви окремо погоджуєтеся на використання цих даних лише для відповіді на запит. '
                'Ми зберігаємо також час отримання, відмітку про згоду й опрацювання.',
                'Заявку бачать працівники з правом керування магазином. Форма '
                'не створює акаунта, не пов’язує звернення із замовленнями та не пересилає '
                'повідомлення в Telegram чи Google Analytics. У щоденну статистику потрапляє '
                'тільки кількість таких заявок.',
                'Для захисту від спаму на 10 хвилин обмежуємо часті звернення за кодами, '
                'утвореними з IP-адреси та контакту. Однакову заявку протягом доби '
                'не дублюємо.',
            ),
            section(
                'Через кабінет або поштою',
                'У кабінеті ми зберігаємо тему, повідомлення, відповіді та час листування '
                'разом з вашим обліковим записом. За наявності підключення призначені менеджери '
                'можуть отримувати повідомлення з діалогу та відповідати через Telegram.',
                f'Також можна написати на {shop}. Якщо додаєте фото або посилання на роботи, '
                'будь ласка, уникайте зайвих відомостей про себе та інших людей.',
            ),
            section(
                'Як ми оцінюємо співпрацю',
                'Індивідуальну знижку погоджує менеджер. Щоб перевіряти швидкість відповідей '
                'та результати співпраці, ми рахуємо реєстрації за пропозицією, час до першої '
                'відповіді на заявку в кабінеті, перші й повторні замовлення та підтверджені '
                'оплати WayForPay цього акаунта. Звіти за 7 і 30 днів спираються на записи '
                'магазину. Перегляди пропозицій і натискання вимірюємо окремо за згодою.',
                'Наш законний інтерес полягає у захисті сайту від зловживань та контролі якості '
                'обслуговування. Обмежуємо таку обробку необхідними даними й враховуємо ваші '
                'права. Ви можете заперечити проти неї.',
            ),
        ),
        page(
            'Файли cookie та аналітика',
            section(
                'Що працює без аналітики',
                'Файли cookie потрібні для входу, кошика, сеансу й запам’ятовування вашого '
                'вибору. Блокування цих файлів може завадити входу або оформленню. Для '
                'підтримки й захисту сайту сервер може записувати IP-адресу, час, адресу '
                'запитаної сторінки, тип браузера та результат запиту.',
            ),
            section(
                'Що вимірюємо за вашою згодою',
                'Магазин і Google Analytics 4 (GA4) вимірюють джерела переходів, перегляди '
                'товарів і пропозицій, використання пошуку та фільтрів, додавання в кошик, '
                'оформлення й окремо підтвердження карткової оплати. Google може визначити '
                'приблизний регіон за IP-адресою. Статистика містить умовні ідентифікатори '
                'браузера й транзакції, тип пристрою, сегмент покупки, товари, кількість, '
                'ціну та валюту.',
                'За оновленою згодою фіксуємо також швидкість завантаження сторінок, категорії помилок, '
                'повторні натискання та час між кроками. У вкладці до 30 хвилин пов’язуємо '
                'спроби після помилки. У замовленні можемо зберегти джерело переходу, пристрій '
                'і категорію покупця. Модуль не передає до GA4 контакти, пошукові запити, '
                'тексти повідомлень, вміст полів, документи кабінету чи банківські реквізити.',
            ),
            section(
                'Окремий дозвіл на журнал підтримки',
                'За ввімкненої аналітики можна додатково дозволити магазину пов’язувати '
                'проблеми кошика й оформлення з акаунтом після входу або сеансом гостя, '
                'замовленням, пристроєм, категорією покупця, товаром і кількістю. Для гурту '
                'журнал може фіксувати недоступність товарів та зміну складу. Код вкладки діє '
                'до 30 хвилин. Ці записи доступні адміністраторам магазину протягом 14 днів.',
            ),
            section(
                'Як змінити рішення',
                'Відкрийте «Налаштування аналітики» на вітрині. Можна відмовитися від '
                'аналітики або зняти позначку журналу й зберегти вибір. Це зупинить '
                'відповідний збір у цьому браузері. Попередні записи автоматично не '
                'видаляються. Купувати можна й без згоди. Докладніше на '
                'https://kreul.com.ua/analytics-cookies/',
            ),
        ),
        page(
            'Одержувачі, строки й ваші права',
            section(
                'Кому потрібні дані',
                'Для доставки «Нова пошта» отримує дані одержувача й відправлення. Можна '
                'обрати самовивіз. Залежно від оплати дані операції та потрібні контакти '
                'обробляють WayForPay для карток, NovaPay для післяплати або ПУМБ для '
                'переказу на рахунок. Дані картки вводьте на сторінці платіжного сервісу.',
                'Для чека через Checkbox передаємо склад покупки, суми й за потреби адресу '
                'для надсилання чека. У системі ФОЛІО ведемо облік покупців, замовлень '
                'і розрахунків. Доступ до даних у межах роботи можуть мати уповноважені '
                'працівники, постачальники хостингу, пошти, резервного копіювання й технічної '
                'підтримки. На законну вимогу дані можуть отримувати державні органи.',
                'Постачальники інтернет-сервісів, зокрема Google і Telegram, можуть обробляти '
                'відомості за межами України. Умови таких передач визначаються вимогами '
                'законодавства про захист персональних даних і договорами з постачальниками.',
            ),
            section(
                'Як довго зберігаємо відомості',
                'Гостьові заявки для майстрів видаляємо з робочої бази під час щоденного '
                'очищення через 30 днів після отримання, навіть без відповіді. Добові '
                'підсумки щодо пропозицій зберігаємо 30 днів.',
                'Для вибору аналітики та файлів cookie GA4 встановлено 180 днів. Строк '
                'зберігання даних користувачів і подій GA4 становить 14 місяців без '
                'подовження через нову активність. Для зведених звітів Google діють окремі '
                'правила.',
                'Дані кабінету й листування зберігаємо, доки вони потрібні для обслуговування. '
                'Документи про замовлення, оплату, чеки та повернення зберігаємо у строки, '
                'яких вимагає закон, з урахуванням перевірок і спорів.',
            ),
            section(
                'Як звернутися',
                f'Пишіть на {email} або за адресою магазину. Вкажіть суть запиту та '
                'мінімум відомостей для пошуку запису. Можемо попросити підтвердити особу.',
                'Ви маєте право знати джерела, мету, склад даних і одержувачів, отримати доступ, '
                'відкликати згоду, заперечити проти обробки, вимагати виправлення або видалення '
                'неточних чи незаконно оброблених даних. Можна звернутися до Уповноваженого '
                'Верховної Ради України з прав людини або до суду.',
                'Статті 8, 11, 12 і 29 Закону України «Про захист персональних даних» '
                'https://zakon.rada.gov.ua/laws/show/2297-17#Text',
                'Роз’яснення Уповноваженого https://www.ombudsman.gov.ua/uk/zahist-personalnih-danih-faq',
            ),
        ),
        page(
            'Питання перед затвердженням',
            section(
                'Для власника. Не публікувати',
                'Це робоча редакція для перевірки. Дата підготовки не означає набрання '
                'чинності. Затвердження тексту, публікація та зміна налаштувань сайту '
                'є окремими рішеннями.',
            ),
            section(
                'Які строки встановити для обов’язкових документів?',
                'Залишено відкритим за рішенням власника. Уточнити для кожного виду документа '
                'строк і дату початку його відліку з урахуванням перевірок та спорів.',
                'Замовлення __________   Оплати __________   Чеки __________   Повернення __________',
            ),
            section(
                'Які погоджені строки вже виконуються?',
                'Звірити з фактичними налаштуваннями перед внесенням до публічного тексту. '
                'Для звичайних звернень без покупки погоджено 12 місяців після закриття. '
                'Окрема гостьова форма для майстрів має коротший строк у 30 днів від отримання.',
                'Для додаткових аналітичних полів замовлення погоджено 14 місяців після '
                'оформлення. Кабінет переглянути через 24 місяці без входу чи замовлення. '
                'Перевірити незавершені операції й попередити за 30 днів до можливого видалення.',
                'Погоджено 30 днів для звичайних журналів доступу та ротацію робочих резервних '
                'копій до 90 днів. Перевірити повторне застосування видалень і відкликань '
                'після відновлення, очищення заявок і журналу підтримки. Окремо визначити '
                'строки для інцидентів, платежів, фіскальних журналів і обов’язкових архівів.',
            ),
            section(
                'Хто має доступ і де обробляють дані?',
                'Звірити контакти з реквізитами на сайті. Підтвердити доступи менеджерів і '
                'підрядників, використання Telegram, системи ФОЛІО, Checkbox, хостингу, пошти '
                'й резервних копій. Уточнити одержувачів, країни й підстави передачі, захист '
                'і порядок роботи із запитами. Оцінити законний інтерес для звітів і захисту.',
            ),
            section(
                'Чи відповідають налаштування тексту?',
                'Перевірити строки cookie, GA4, зв’язки з Google Ads та роботу згоди до вибору '
                'і після відкликання. Перевірити посилання у формах. Рекламна підписка потребує '
                'окремого рішення. Для майбутніх листів погоджено строк до відкликання, максимум '
                '24 місяці від підписки або нового явного підтвердження.',
                'Редакція _________   Дата набрання чинності __________   Підпис __________',
            ),
            internal=True,
        ),
    ]
    return {'title': TITLE, 'version': VERSION, 'date': DATE, 'pages': pages}


def load_profile(path):
    if path is None:
        return FIELDS
    profile = json.loads(path.read_text(encoding='utf-8'))
    if (
        not isinstance(profile, dict)
        or set(profile) != set(FIELDS)
        or any(not isinstance(value, str) or not value.strip() for value in profile.values())
    ):
        raise ValueError('Provide only the five non-empty contact fields listed in FIELDS.')
    return profile


def plain_text(draft):
    lines = [LABEL]
    for item in draft['pages']:
        lines.append('## ' + item['title'])
        for group in item['sections']:
            lines.append('### ' + group['heading'])
            lines.extend(group['paragraphs'])
    return '\n\n'.join(lines) + '\n'


def html_document(draft):
    def link(text):
        return re.sub(r'https://[^\s<>]+', r'<a href="\g<0>">\g<0></a>', escape(text))

    blocks = [
        '<!doctype html><html lang="uk"><head><meta charset="utf-8">',
        '<meta name="viewport" content="width=device-width,initial-scale=1">',
        '<meta name="robots" content="noindex,nofollow">',
        f'<title>{escape(TITLE)} · {escape(LABEL)}</title>',
        '<style>body{margin:0 auto;padding:1rem;max-width:48rem;font:1rem/1.5 system-ui;color:#222}'
        'h1,h2,h3{line-height:1.15}h1,h2{font-size:1.6rem}h3{margin-bottom:0}p{margin:.5em 0}'
        'header,a{color:#165849}a{overflow-wrap:anywhere}section,aside{margin:2rem 0}'
        'aside{border-top:3px solid #925107;padding-top:1rem}aside header{color:#844100}'
        '@page{size:A4;margin:18mm}@media print{body{padding:0;font:10.5pt/1.32 Arial,sans-serif}'
        'section,aside{margin:0;break-before:page}section:first-child{break-before:auto}'
        'h1,h2,h3{break-after:avoid}a{font-size:9pt}}</style></head><body>',
    ]
    for index, item in enumerate(draft['pages']):
        tag = 'aside' if item['internal'] else 'section'
        level = 'h1' if index == 0 else 'h2'
        blocks.append(f'<{tag}><header>{escape(LABEL)}</header>')
        blocks.append(f'<{level}>{escape(item["title"])}</{level}>')
        for group in item['sections']:
            blocks.append(f'<h3>{escape(group["heading"])}</h3>')
            blocks.extend(f'<p>{link(paragraph)}</p>' for paragraph in group['paragraphs'])
        blocks.append(f'</{tag}>')
    return '\n'.join(blocks + ['</body></html>', ''])


def save_docx(draft, path, seller):
    from docx import Document
    from docx.enum.text import WD_ALIGN_PARAGRAPH, WD_TAB_ALIGNMENT
    from docx.opc.constants import RELATIONSHIP_TYPE as RT
    from docx.shared import Cm, Pt, RGBColor
    from docx.oxml import OxmlElement
    from docx.oxml.ns import qn

    doc = Document()
    doc.core_properties.title = draft['title']
    doc.core_properties.author = "Лавка Художника"
    doc.core_properties.subject = "Проєкт для погодження, редакція " + draft['version']
    doc.core_properties.language = "uk-UA"
    sec = doc.sections[0]
    sec.page_width, sec.page_height = Cm(21), Cm(29.7)
    sec.left_margin = sec.right_margin = Cm(2.1)
    sec.top_margin = sec.bottom_margin = Cm(2)
    sec.header_distance = sec.footer_distance = Cm(1)
    for name, sz, bold, before, after in [
        ('Normal', 12, False, 0, 7),
        ('Title', 19, True, 0, 10),
        ('Heading 1', 17, True, 0, 10),
        ('Heading 2', 13, True, 11, 6),
        ('Header', 9, False, 0, 0),
        ('Footer', 9, False, 0, 0),
    ]:
        st = doc.styles[name]
        st.font.size = Pt(sz)
        st.font.name = 'Arial'
        st.font.color.rgb = RGBColor.from_string('000000')
        st.font.bold = bold
        st.paragraph_format.space_before = Pt(before)
        st.paragraph_format.space_after = Pt(after)
        st.paragraph_format.line_spacing = 1.13
        st.paragraph_format.widow_control = True
        if bold:
            st.paragraph_format.keep_with_next = True
        for border in st.element.xpath('./w:pPr/w:pBdr'):
            border.getparent().remove(border)
        for fonts in st.element.xpath('./w:rPr/w:rFonts'):
            for key in list(fonts.attrib):
                if 'theme' in key.lower():
                    del fonts.attrib[key]
        lang = OxmlElement("w:lang")
        lang.set(qn('w:val'), 'uk-UA')
        st.element.get_or_add_rPr().append(lang)
    doc.styles['Header'].paragraph_format.tab_stops.clear_all()
    hp = sec.header.paragraphs[0]
    hp.paragraph_format.tab_stops.clear_all()
    hp.paragraph_format.tab_stops.add_tab_stop(Cm(16.8), WD_TAB_ALIGNMENT.RIGHT)
    hp.add_run('Лавка Художника').bold = True
    hp.add_run(f'\tПроєкт для погодження, версія {draft["version"]} від {draft["date"]}')
    fp = sec.footer.paragraphs[0]
    fp.alignment = WD_ALIGN_PARAGRAPH.CENTER

    def field(label):
        r = fp.add_run()
        for n in ('begin', 'instrText', 'separate', 't', 'end'):
            if n in ('instrText', 't'):
                e = OxmlElement('w:' + n)
                e.text = ' ' + label + ' ' if n == 'instrText' else '1'
            else:
                e = OxmlElement('w:fldChar')
                e.set(qn('w:fldCharType'), n)
            r._r.append(e)

    fp.add_run('Сторінка ')
    field('PAGE')
    fp.add_run(' з ')
    field('NUMPAGES')

    def link(p, url, label):
        h = OxmlElement('w:hyperlink')
        h.set(qn("r:id"), p.part.relate_to(url, RT.HYPERLINK, is_external=True))
        run = p.add_run(label)
        run.font.underline = True
        run.font.color.rgb = RGBColor.from_string('184463')
        h.append(run._r)
        p._p.append(h)

    def content(p, t):
        if 'zakon.rada.gov.ua' in t or 'ombudsman.gov.ua' in t:
            label, url = t.rsplit(' ', 1)
            link(p, url, label)
            return
        for token in re.split(r'(https://[^ ]+|[\w.+-]+@[\w.-]+\.[A-Za-z]+)', t):
            if token.startswith("https://"):
                link(
                    p,
                    token,
                    {
                        'https://kreul.com.ua/': 'kreul.com.ua',
                        'https://kreul.com.ua/dlia-maistriv/': '«Для майстрів»',
                        'https://kreul.com.ua/analytics-cookies/': 'сторінці «Аналітика та cookies».',
                    }.get(token, token),
                )
            elif '@' in token:
                link(p, 'mailto:' + token, token)
            else:
                p.add_run(token)

    for n, item in enumerate(draft['pages']):
        title = doc.add_paragraph(item['title'], style='Heading 1' if n else 'Title')
        if n:
            title.paragraph_format.page_break_before = True
        for group in item['sections']:
            hh = doc.add_paragraph(group['heading'], style='Heading 2')
            if n > 2:
                hh.paragraph_format.space_before = Pt(5)
            for t in group['paragraphs']:
                p = doc.add_paragraph()
                if n > 2:
                    p.paragraph_format.space_after = Pt(5)
                if t.startswith('Редакція _'):
                    p.paragraph_format.space_before = Pt(46)
                    p.paragraph_format.keep_with_next = True
                    p.paragraph_format.keep_together = True
                    p.add_run('Підпис _______________    Дата ______________    Чинна з ______________')
                    pn = doc.add_paragraph(seller + ', версія ' + draft['version'])
                    pn.runs[0].font.size = Pt(10)
                elif t.startswith('Замовлення __'):
                    p.add_run(t).font.size = Pt(10)
                else:
                    content(p, t)
    doc.save(path)


def build(out_dir=OUT, profile=None, docx=True):
    details = load_profile(profile)
    draft = policy(details)
    out_dir.mkdir(mode=0o700, parents=True, exist_ok=True)
    files = {
        'policy.json': json.dumps(draft, ensure_ascii=False, indent=2) + '\n',
        'policy.txt': plain_text(draft),
        'policy.html': html_document(draft),
    }
    for name, data in files.items():
        path = out_dir / name
        path.touch(mode=0o600)
        path.write_text(data, encoding='utf-8')
        print(path)
    if docx:
        path = out_dir / 'policy.docx'
        path.touch(mode=0o600)
        save_docx(draft, path, details["seller"])
        print(path)


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--profile', type=Path, help='Private JSON with the five contact fields')
    parser.add_argument('--out-dir', type=Path, default=OUT)
    parser.add_argument('--no-docx', action='store_true', help='Skip Word output and python-docx')
    args = parser.parse_args()
    build(args.out_dir, args.profile, not args.no_docx)
