<script setup>

import {useForm, Link, usePage, router} from '@inertiajs/vue3';

import InputError from '@/Components/InputError.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import SpinnerAction from "@/Components/SpinnerAction.vue";
import InputLabel from "@/Components/InputLabel.vue";
import {computed, ref, watch, onMounted} from "vue";
import Multiselect from 'vue-multiselect'
import axios from 'axios';
import TextInput from "@/Components/TextInput.vue";
import mapboxgl from 'mapbox-gl';
import MapboxGeocoder from '@mapbox/mapbox-gl-geocoder';
import '@mapbox/mapbox-gl-geocoder/dist/mapbox-gl-geocoder.css';
import 'mapbox-gl/dist/mapbox-gl.css';
import AddressFieldGroup from "@/Components/AddressFieldGroup.vue";
import QuestionForm from "@/Components/QuestionForm.vue";
import __ from "@/lang.js";
import PublishProjectModal from "@/Components/Project/PublishProjectModal.vue";

const props = defineProps({
    // Blokada edycji: do kiedy można edytować, czy ogłoszenie było już opublikowane
    editState: Object,
    categories: Array,
    workingModes: Array,
    typesOfContract: Array,
    countries: Array,
    workingPlaces: Array,
    workLoads: Array,
    shiftWorks: Array,
    payoutModes: Array,
    days: Array,
    salaryPeriods: Array,
    paySystems: Array,
    offers: Array,
    waits: Array,
    experiences: Array,
    welcomes: Array,
    educations: Array,
    project: { type: Object, required: true },
    currencies: Array,
    cvs: Array,
    externalCompanies: Array,
    langLevels: Array,
});

const getCurrencyFlag = (currency) => {
    if (!currency || !currency.name) return '';
    const code = currency.name.toLowerCase();
    if (code === 'eur') return 'eu';
    if (code === 'usd') return 'us';
    if (code === 'gbp') return 'gb';
    return code.substring(0, 2);
}

const sortLangs = computed(() => {
    const excludedLangs = ['am', 'ps', 'bn', 'dz', 'zh', 'ka', 'ja', 'km', 'ko', 'dv', 'th'];
    const languages = props.languages || usePage().props.languages;

    if (!languages || !Array.isArray(languages)) {
        return [];
    }

    return languages
        .filter(lang => lang?.value && !excludedLangs.includes(lang.value))
        .sort((a, b) => (a.label || '').localeCompare(b.label || ''));
})

const addLang = () => {
    form.langs.push({
        name: null,
        level: null
    });
};

const removeLang = (index) => {
    form.langs.splice(index, 1);
};

// Kroki formularza
const currentStep = ref(1);
const totalSteps = 3; // Zmieniono na 3 kroki
const isValidating = ref(false);

const isReporting = ref(false);
const missingName = ref('');
const statusMessage = ref('');
const isError = ref(false);
const isLoading = ref(false);

const submitMissingPosition = () => {
    if (!missingName.value) return;

    isLoading.value = true;
    isError.value = false;
    statusMessage.value = '';

    router.post(route('projects.report-missing'), {
        position_name: missingName.value
    }, {
        preserveScroll: true,
        onSuccess: () => {
            missingName.value = '';
            setTimeout(() => isReporting.value = false, 3000);
        },
        onError: () => {
            isError.value = true;
        },
        onFinish: () => {
            isLoading.value = false;
        }
    });
};

const validateStep = async (step) => {
    form.clearErrors();
    isValidating.value = true;
    try {
        const response = await axios.post(route('projects.validate-step'), {
            step: step,
            ...form.data()
        });

        isValidating.value = false;
        return response.data.valid;
    } catch (error) {
        isValidating.value = false;

        if (error.response && error.response.status === 422) {
            // Ustawienie błędów walidacji z backendu
            const errors = error.response.data.errors;
            Object.keys(errors).forEach(key => {
                form.setError(key, errors[key][0]);
            });

            // Scroll do pierwszego błędu
            setTimeout(() => {
                const errors = Array.from(document.querySelectorAll(".text-red-600"));
                const firstVisibleError = errors.find(el => {
                    const style = window.getComputedStyle(el);
                    return style.display !== "none" && style.visibility !== "hidden" && el.getBoundingClientRect().height > 0;
                });

                if (firstVisibleError) {
                    const offset = 100;
                    const elementPosition = firstVisibleError.getBoundingClientRect().top;
                    const offsetPosition = elementPosition + window.pageYOffset - offset;

                    window.scrollTo({
                        top: offsetPosition,
                        behavior: "smooth"
                    });
                }
            }, 100);

            return false;
        }

        console.error(__('translate.validationError'), error);
        return false;
    }
};

const nextStep = async () => {
    if (currentStep.value < totalSteps) {
        // Walidacja aktualnego kroku
        const isValid = await validateStep(currentStep.value);

        if (isValid) {
            currentStep.value++;
            window.scrollTo({ top: 0, behavior: 'smooth' });
        }
    }
};

const prevStep = () => {
    if (currentStep.value > 1) {
        // Czyszczenie błędów przy cofaniu
        form.clearErrors();
        currentStep.value--;
        window.scrollTo({ top: 0, behavior: 'smooth' });
    }
};

const goToStep = async (step) => {
    if (step >= 1 && step <= totalSteps) {
        // Jeśli idziemy do przodu, walidujemy wszystkie poprzednie kroki
        if (step > currentStep.value) {
            for (let i = currentStep.value; i < step; i++) {
                const isValid = await validateStep(i);
                if (!isValid) {
                    return; // Zatrzymaj jeśli którykolwiek krok nie jest poprawny
                }
            }
        }

        // Czyszczenie błędów przy cofaniu
        if (step < currentStep.value) {
            form.clearErrors();
        }

        currentStep.value = step;
        window.scrollTo({ top: 0, behavior: 'smooth' });
    }
};

const form = useForm({

    category: props.project.category,
    categorySub: props.project.categorySub,
    profession: props.project.profession,
    position: props.project.position,
    title: props.project.title,
    currency: props.project.currency,
    basicSalaryFrom: props.project.basicSalaryFrom,
    basicSalaryTo: props.project.basicSalaryTo,
    salary_type: props.project.salary_type || 'brutto',
    bonusSalaryFrom: props.project.bonusSalaryFrom || '',
    bonusSalaryTo: props.project.bonusSalaryTo || '',
    hoursFrom: props.project.hoursFrom || '',
    hoursTo: props.project.hoursTo || '',
    workLoad: props.workLoads.find(load => (load.id || load.value) === (props.project.workLoad?.id || props.project.workLoad?.value || props.project.workLoad)) || props.project.workLoad,
    education: props.project.education,
    shiftWork: props.project.shiftWork,
    payoutMode: props.payoutModes.find(mode => (mode.id || mode.value) === (props.project.payoutMode?.id || props.project.payoutMode?.value || props.project.payoutMode)) || props.project.payoutMode,
    workNight: props.project.workNight,
    workingMode: props.workingModes.filter(mode =>
        props.project.workingMode?.some(pMode => (pMode.id || pMode.value) === mode.id)
    ) ?? [],
    typeOfContract: props.typesOfContract.filter(type =>
        props.project.typeOfContract.some(pType => (pType.id || pType.value) === type.id)
    ) ?? [],
    paySystem: props.paySystems.filter(system =>
        props.project.paySystem?.some(pSystem => (pSystem.id || pSystem.value) === system.id)
    ) ?? [],
    workingPlace: props.workingPlaces.find(place => (place.id || place.value) === (props.project.workingPlace?.id || props.project.workingPlace?.value || props.project.workingPlace)) || props.project.workingPlace,
    salaryPeriod: props.salaryPeriods.find(period => (period.id || period.value) === (props.project.salary_period?.id || props.project.salary_period?.value || props.project.salary_period)) || props.project.salary_period,
    country: props.project.country ?? [],
    days: props.days.filter(day =>
        props.project.days?.some(pDay => (pDay.id || pDay.value) === day.id)
    ) ?? [],
    offer: props.offers.filter(item =>
        props.project.offer?.some(pItem => (pItem.id || pItem.value) === item.id)
    ) ?? [],
    wait: props.waits.filter(item =>
        props.project.wait?.some(pItem => (pItem.id || pItem.value) === item.id)
    ) ?? [],
    experience: props.project.experience ?? [],
    welcome: props.welcomes.filter(item =>
        props.project.welcome?.some(pItem => (pItem.id || pItem.value) === item.id)
    ) ?? [],
    detailProjects:  props.project.detailprojects.map(el=>el.id) ?? [],
    countryWork: props.project.countryWork,
    streetWork: props.project.streetWork,
    streetWorkNumber: props.project.streetWorkNumber,
    postalWork: props.project.postalWork,
    cityWork: props.project.cityWork,
    lat: props.project.lat,
    lng: props.project.lng,
    inclusive_recruitment: props.project.inclusive_recruitment ?? false,
    disability_friendly: props.project.disability_friendly ?? false,
    cv: props.cvs.filter(cv =>
        props.project.cv?.some(pCv => (pCv.id || pCv.value) === cv.id)
    ) ?? [],
    kraz: props.project.kraz || '',
    questions: props.project.questions ?? [],
    external_company_id: props.externalCompanies.find(
        company => company.id === props.project.external_company_id
    ) || '',
    langs: (props.project.langs || []).map(l => {
        const languages = props.languages || usePage().props.languages || [];
        const levels = props.langLevels || [];

        const langValue = l.name?.value || l.name;
        const levelId = l.level?.id || l.level;

        let language = languages.find(lang => lang.value === langValue);
        if (!language && l.name?.allLabels) {
            language = {
                value: l.name.value,
                label: l.name.allLabels[usePage().props.language] || l.name.label,
                allLabels: l.name.allLabels
            };
        }

        let level = levels.find(level => level.id === levelId);
        if (!level && l.level?.allTranslations) {
            level = {
                id: l.level.id,
                name: l.level.allTranslations[usePage().props.language] || l.level.name,
                allTranslations: l.level.allTranslations
            };
        }

        return {
            name: language || l.name,
            level: level || l.level
        };
    }),
    is_active: props.project.is_active ?? true,






});

// Godzina zakończenia wcześniejsza niż rozpoczęcia = zmiana kończy się następnego dnia (wymaga pracy nocnej)
const hoursEndNextDay = computed(() => !!form.hoursFrom && !!form.hoursTo && form.hoursTo < form.hoursFrom);

const optionsCategory = ref(props.categories);
const optionsCountry = ref(props.countries);
const optionsWorkingPlace = ref(props.workingPlaces);
const optionsCurrency = ref(props.currencies);
const optionsSubCategory = ref([]);
const optionsProfession = ref([]);
const optionsPosition = ref([]);

// Szybkie wyszukiwanie stanowisk
const quickSearch = ref(null);
const allPositionsOptions = ref([]);
const isLoadingPositions = ref(false);

const onSearchChange = async (query) => {
    if (query.length < 2) {
        allPositionsOptions.value = [];
        return;
    }
    isLoadingPositions.value = true;
    try {
        const response = await axios.get(route('projects.search-positions'), {
            params: { query: query }
        });
        allPositionsOptions.value = response.data;
    } catch (error) {
        console.error('Error searching positions:', error);
    } finally {
        isLoadingPositions.value = false;
    }
};

const isAutoFilling = ref(false);
const isFetchingDetails = ref(false);

const publicationReach = ref({
    all: props.project.country && props.project.country.length === 0,
    eu: false,
    europe: false,
    asia: false,
    africa: false,
    north_america: false,
    south_america: false,
    australia: false
});

const showSpecificMarkets = ref(props.project.country && props.project.country.length > 0);

const CONTINENT_TRANSLATION_MAP = {
    europe: 'europe',
    asia: 'asia',
    africa: 'africa',
    north_america: 'north_america',
    south_america: 'south_america',
    australia: 'oceania'
};

const EU_ISO_CODES = ['at', 'be', 'bg', 'hr', 'cy', 'cs', 'cz', 'dk', 'ee', 'fi', 'fr', 'gr', 'es', 'nl', 'ie', 'is', 'li', 'lt', 'lu', 'lv', 'mt', 'de', 'no', 'pl', 'pt', 'ro', 'sk', 'si', 'ch', 'se', 'hu', 'it'];

const updateCountriesFromReach = (reachKey) => {
    const allAvailable = [];
    optionsCountry.value.forEach(group => {
        group.elements.forEach(c => allAvailable.push(c));
    });

    if (reachKey === 'all') {
        const newState = publicationReach.value.all;
        Object.keys(publicationReach.value).forEach(k => {
            publicationReach.value[k] = newState;
        });
        form.country = newState ? [...allAvailable] : [];
        return;
    }

    if (!publicationReach.value[reachKey]) {
        publicationReach.value.all = false;
    }

    const euCodes = new Set(EU_ISO_CODES.map(c => c.toUpperCase()));

    const getTargetCountries = (key) => {
        if (key === 'eu') {
            return allAvailable.filter(c => c.countryCode && euCodes.has(c.countryCode.toUpperCase()));
        }
        const continentTranslationKey = CONTINENT_TRANSLATION_MAP[key];
        if (!continentTranslationKey) return [];

        const localizedContinentName = __(`translate.continents.${continentTranslationKey}`);
        return allAvailable.filter(c => c.continent === localizedContinentName);
    };

    let currentSelection = [...form.country];

    if (publicationReach.value[reachKey]) {
        const toAdd = getTargetCountries(reachKey);
        toAdd.forEach(c => {
            if (!currentSelection.find(item => item.value === c.value)) {
                currentSelection.push(c);
            }
        });
    } else {
        const toRemove = getTargetCountries(reachKey);
        const toRemoveIds = new Set(toRemove.map(c => c.value));

        const otherCheckedRegions = Object.keys(publicationReach.value).filter(k => k !== 'all' && k !== reachKey && publicationReach.value[k]);
        const countriesToKeepFromOthers = new Set();
        otherCheckedRegions.forEach(rk => {
            getTargetCountries(rk).forEach(c => countriesToKeepFromOthers.add(c.value));
        });

        currentSelection = currentSelection.filter(c => {
            if (toRemoveIds.has(c.value)) {
                return countriesToKeepFromOthers.has(c.value);
            }
            return true;
        });
    }

    form.country = currentSelection;
};

const toggleReach = (reach) => {
    updateCountriesFromReach(reach);
};

watch(() => form.country, (newVal) => {
    if (!newVal || !optionsCountry.value) return;

    const allAvailable = [];
    optionsCountry.value.forEach(group => {
        group.elements.forEach(c => allAvailable.push(c));
    });

    const selectedIds = new Set(newVal.map(c => c.value));
    const selectedIsoCodes = new Set(newVal.map(c => c.countryCode?.toUpperCase()));

    // Synchronizacja regionów kontynentalnych
    Object.keys(CONTINENT_TRANSLATION_MAP).forEach(reachKey => {
        const continentTranslationKey = CONTINENT_TRANSLATION_MAP[reachKey];
        const localizedContinentName = __(`translate.continents.${continentTranslationKey}`);
        const countriesInRegion = allAvailable.filter(c => c.continent === localizedContinentName);

        if (countriesInRegion.length > 0) {
            publicationReach.value[reachKey] = countriesInRegion.every(c => selectedIds.has(c.value));
        } else {
            publicationReach.value[reachKey] = false;
        }
    });

    // Synchronizacja regionu EU
    const euCodes = EU_ISO_CODES.map(c => c.toUpperCase());
    const availableEu = allAvailable.filter(c => c.countryCode && euCodes.includes(c.countryCode.toUpperCase()));

    if (availableEu.length > 0) {
        publicationReach.value.eu = availableEu.every(c => selectedIds.has(c.value));
    } else {
        publicationReach.value.eu = false;
    }

    // Cały świat - zaznaczamy jeśli wszystkie kraje są wybrane
    const allRegionsChecked = Object.keys(publicationReach.value).filter(k => k !== 'all').every(k => publicationReach.value[k]);
    const isGlobal = selectedIds.size >= allAvailable.length && allAvailable.length > 0;

    publicationReach.value.all = allRegionsChecked || isGlobal;
}, { deep: true, immediate: true });

onMounted(() => {
    if (form.country && form.country.length === 0) {
        // Jeśli brak krajów, ustawiamy "Cały świat" i wypełniamy multiselect
        publicationReach.value.all = true;
        updateCountriesFromReach('all');
    }
});

watch(optionsCountry, (newVal) => {
    if (newVal && newVal.length > 0 && publicationReach.value.all && form.country.length === 0) {
        updateCountriesFromReach('all');
    }
}, { immediate: true });

const onPositionSelect = async (selectedOption) => {
    if (!selectedOption) return;

    // Najpierw bezwzględnie czyścimy wybrane obowiązki, aby nie "doklejały" się do nowego stanowiska
    form.detailProjects = [];

    isAutoFilling.value = true;
    isFetchingDetails.value = true;
    const path = selectedOption.path || [];
    const fullPath = [...path, selectedOption];

    try {
        // Czyścimy poprzednie wartości kategorii
        form.category = null;
        form.categorySub = null;
        form.profession = null;
        form.position = null;
        // form.detailProjects = []; // już wyczyszczone wyżej dla pewności przed jakimkolwiek await

        // Poziom 1: Branża
        if (fullPath[0]) {
            form.category = {
                id: fullPath[0].id,
                value: fullPath[0].id,
                name: fullPath[0].name,
                allTranslations: fullPath[0].allTranslations
            };
            optionsSubCategory.value = (await axios.get(route('getChildsCategory', fullPath[0].id))).data;
        }

        // Poziom 2: Podbranża
        if (fullPath[1]) {
            form.categorySub = {
                id: fullPath[1].id,
                value: fullPath[1].id,
                name: fullPath[1].name,
                allTranslations: fullPath[1].allTranslations
            };
            optionsProfession.value = (await axios.get(route('getChildsCategory', fullPath[1].id))).data;
        }

        // Poziom 3: Zawód
        if (fullPath[2]) {
            form.profession = {
                id: fullPath[2].id,
                value: fullPath[2].id,
                name: fullPath[2].name,
                allTranslations: fullPath[2].allTranslations,
                detailprojects: []
            };
            const profDetails = await axios.get(route('projects.category-details', fullPath[2].id));
            form.profession.detailprojects = profDetails.data.detailprojects || [];

            optionsPosition.value = (await axios.get(route('getChildsCategory', fullPath[2].id))).data;
        }

        // Poziom 4: Stanowisko
        if (fullPath[3]) {
            form.position = {
                id: fullPath[3].id,
                value: fullPath[3].id,
                name: fullPath[3].name,
                allTranslations: fullPath[3].allTranslations,
                detailprojects: []
            };
            const posDetails = await axios.get(route('projects.category-details', fullPath[3].id));
            form.position.detailprojects = posDetails.data.detailprojects || [];
        } else if (fullPath.length === 3) {
            // Jeśli wybrano zawód, a nie stanowisko, możemy opcjonalnie dociągnąć stanowiska do dropdowna
            optionsPosition.value = (await axios.get(route('getChildsCategory', fullPath[2].id))).data;
        }

    } catch (error) {
        console.error('Error in onPositionSelect:', error);
    } finally {
        isAutoFilling.value = false;
        isFetchingDetails.value = false;
    }
};

const onQuickSearchSelect = (selectedOption) => {
    onPositionSelect(selectedOption);
};
let workingModeSelect = ref([]);
let workLoadSelect = ref(null);
let typesOfContractSelect = ref([]);
let paySystemSelect = ref([]);
const salaryTypeOptions = [
    { value: 'brutto', label: __('translate.brutto') },
    { value: 'netto', label: __('translate.netto') }
];
let payoutModeSelect = ref(null);
let daySelect = ref([]);
let offerSelect = ref([]);
let welcomeSelect = ref([]);
let waitSelect = ref([]);
let cvSelect = ref([]);
let educationSelect = ref(null);

const toggleCvType = (cv) => {
    const index = form.cv.findIndex(item => item.id === cv.id);
    if (index === -1) {
        form.cv.push(cv);
    } else {
        form.cv.splice(index, 1);
    }
};

const toggleArrayItem = (item, formArray) => {
    const itemId = (typeof item === 'object' && item !== null) ? (item.id || item.value) : item;
    const index = formArray.findIndex(i => {
        const iId = (typeof i === 'object' && i !== null) ? (i.id || i.value) : i;
        return iId === itemId;
    });

    if (index === -1) {
        formArray.push(item);
    } else {
        formArray.splice(index, 1);
    }
};

// Filtry dla sekcji Oczekujemy, Mile widziane i Oferujemy
const waitFilter = ref('');
const welcomeFilter = ref('');
const offerFilter = ref('');
const dutyFilter = ref('');

// Computed properties dla przefiltrowanych list
const filteredWaits = computed(() => {
    if (!props.waits) return [];
    if (!waitFilter.value.trim()) return props.waits;

    const search = waitFilter.value.toLowerCase().trim();
    return props.waits.filter(wait =>
        wait.name.toLowerCase().includes(search)
    );
});

const filteredWelcomes = computed(() => {
    if (!props.welcomes) return [];
    if (!welcomeFilter.value.trim()) return props.welcomes;

    const search = welcomeFilter.value.toLowerCase().trim();
    return props.welcomes.filter(welcome =>
        welcome.name.toLowerCase().includes(search)
    );
});

const filteredOffers = computed(() => {
    if (!props.offers) return [];
    if (!offerFilter.value.trim()) return props.offers;

    const search = offerFilter.value.toLowerCase().trim();
    return props.offers.filter(offer =>
        offer.name.toLowerCase().includes(search)
    );
});

const filteredDuties = computed(() => {
    const duties = (form.position && form.position.detailprojects && form.position.detailprojects.length > 0)
        ? form.position.detailprojects
        : (form.profession && form.profession.detailprojects ? form.profession.detailprojects : []);

    if (!duties || duties.length === 0) return [];
    if (!dutyFilter.value.trim()) return duties;

    const search = dutyFilter.value.toLowerCase().trim();
    const lang = usePage().props.language;

    return duties.filter(duty =>
        duty.name[lang]?.toLowerCase().includes(search)
    );
});

watch(() => form.category, async (category) => {
    if (isAutoFilling.value) return;
    if (form.category) {
        optionsSubCategory.value =(await axios.get(route('getChildsCategory',category.value))).data
    }
    optionsProfession.value = [];
    optionsPosition.value = [];
    form.categorySub = '';
    form.profession = '';
    form.position = '';
    form.detailProjects = [];
});
watch(() => form.categorySub, async (categorySub) => {
    if (isAutoFilling.value) return;
    if (form.categorySub) {
        optionsProfession.value =(await axios.get(route('getChildsCategory',categorySub.value))).data
    }
    optionsPosition.value = [];
    form.profession = '';
    form.position = '';
    form.detailProjects = [];

});

watch(() => form.profession, async (profession) => {
    if (isAutoFilling.value) return;
    if (form.profession) {
        optionsPosition.value =(await axios.get(route('getChildsCategory',profession.value))).data
    }
    form.position = '';
    form.detailProjects = [];

});
watch(() => form.position, async (position) => {
    if (isAutoFilling.value) return;
    form.title = '';
    form.detailProjects = [];
});

const addAll = () => {
    const duties = (form.position && form.position.detailprojects && form.position.detailprojects.length > 0)
        ? form.position.detailprojects
        : (form.profession && form.profession.detailprojects ? form.profession.detailprojects : []);

    if (duties && duties.length > 0) {
        form.detailProjects = duties.map(el => el.id);
    }
}
const zeroAll = () => {
    form.detailProjects = []
}
// Pierwsza aktywacja w edycji to publikacja - wymaga potwierdzenia (potem edycja tylko przez 24h)
const showPublishModal = ref(false);
const submitProject = () => {
    if (!props.editState?.published && form.is_active) {
        showPublishModal.value = true;
        return;
    }
    updateProject();
};

const editableUntilText = computed(() => props.editState?.editable_until
    ? new Date(props.editState.editable_until).toLocaleString(usePage().props.language || 'pl', { dateStyle: 'short', timeStyle: 'short' })
    : null);

// Po publikacji pracodawcy, stawki i miejsca pracy nie można zmienić (szkic - np. duplikat - poprawia się cały)
const fieldsLocked = computed(() => !!props.editState?.published);

// Miejsca pracy nie można zmienić - adres tylko do podglądu
const lockedAddress = computed(() => [
    [form.streetWork, form.streetWorkNumber].filter(v => v && v !== '-').join(' '),
    [form.postalWork !== '-' ? form.postalWork : '', form.cityWork].filter(Boolean).join(' '),
].filter(Boolean).join(', '));

const updateProject = () => {
    form.put(route('projects.update',props.project), {
        errorBag: 'updateProject',
        onFinish: () => (showPublishModal.value = false),
        preserveScroll: true,
        onSuccess: () => {
            // form.reset();
        },
        onError: () => {
            setTimeout(() => {
                const errors = Array.from(document.querySelectorAll(".text-red-600"));
                const firstVisibleError = errors.find(el => {
                    const style = window.getComputedStyle(el);
                    return style.display !== "none" && style.visibility !== "hidden" && el.getBoundingClientRect().height > 0;
                });

                if (firstVisibleError) {
                    const offset = 100;
                    const elementPosition = firstVisibleError.getBoundingClientRect().top;
                    const offsetPosition = elementPosition + window.pageYOffset - offset;

                    window.scrollTo({
                        top: offsetPosition,
                        behavior: "smooth"
                    });
                }
            }, 100);
        }
    });
};


const addToArray = (array,name) =>{
    if(array.includes(name)){
        let found = array.indexOf(name);
        array.splice(found, 1);
    } else {
        array.push(name)
    }
}

const clearAddressFields = () => {
    form.streetWork = '';
    form.streetWorkNumber = '';
    form.postalWork = '';
    form.cityWork = '';
    form.lat = '';
    form.lng = '';

    if (marker.value) {
        marker.value.remove();
        marker.value = null;
    }
};

const clearCountry = () => {
    form.countryWork = '';
    clearAddressFields();
}

// Mapbox
const mapContainer = ref(null);
const map = ref(null);
const marker = ref(null);
const geocoder = ref(null);
const geocoderContainer = ref(null);

const initializeMap = () => {
    if (!form.countryWork || map.value) return;

    mapboxgl.accessToken = usePage().props.mapboxToken;

    const initialCoords = (form.lat && form.lng)
        ? [form.lng, form.lat]
        : [19.1451, 51.9194];

    map.value = new mapboxgl.Map({
        container: mapContainer.value,
        style: "mapbox://styles/mapbox/light-v11",
        center: initialCoords,
        zoom: (form.lat && form.lng) ? 14 : 6,
        attributionControl: false
    });

    map.value.addControl(new mapboxgl.NavigationControl());

    // Edycja: miejsca pracy nie można zmienić - mapa tylko pokazuje zapisaną lokalizację, bez wyszukiwarki
    if (!geocoderContainer.value) return;

    // Dodaj Geocoder (autocomplete)
    geocoder.value = new MapboxGeocoder({
        accessToken: mapboxgl.accessToken,
        mapboxgl: mapboxgl,
        marker: false,
        placeholder: __('translate.enterAddress'),
        countries: form.countryWork?.countryCode?.toLowerCase() || 'pl',
        // Miasto zapisujemy zawsze po polsku (albo w oryginale, gdy nie ma polskiej nazwy), niezależnie od języka
        // rekrutera - inaczej np. Chorzów z ukraińskiej wersji strony zapisuje się jako "Хожув" i tak widzą go wszyscy
        language: 'pl',
    });

    geocoderContainer.value.appendChild(geocoder.value.onAdd(map.value));

    // Obsługa wyboru miejsca z autocomplete
    geocoder.value.on('result', (e) => {
        const place = e.result;

        // Czyścimy poprzedni adres dopiero po wybraniu nowego miejsca - samo pisanie w wyszukiwarce
        // (bez wyboru) nie może kasować zapisanego adresu i współrzędnych
        clearAddressFields();

        // Dodaj nowy marker
        marker.value = new mapboxgl.Marker({ color: '#0A2C5C' })
            .setLngLat(place.center)
            .addTo(map.value);

        // Wypełnij pola formularza
        fillAddressFromGeocoder(place);
    });
    // Obsługa braku wyników w autocomplete
    geocoder.value.on('results', (e) => {
        if (e && e.features && e.features.length === 0) {
            // Mapbox potrzebuje chwili na wyrenderowanie kontenera z błędem
            setTimeout(() => {
                // Znajdź domyślny element z tekstem "No results found" wewnątrz geokodera
                const noResultsElement = document.querySelector('.mapbox-gl-geocoder--error');

                if (noResultsElement) {
                    // Podmień na dowolny uniwersalny klucz tłumaczenia z Twojego systemu
                    noResultsElement.innerHTML = __('translate.noResults');
                }
            }, 20); // minimalne opóźnienie, aby DOM zdążył się zaktualizować
        }
    });
};

const fillAddressFromGeocoder = (place) => {
    // Wyciągnij komponenty adresu z Mapbox
    const context = place.context || [];

    // Ulica i numer
    if (place.place_type.includes('address')) {
        form.streetWork = place.text || '';
        form.streetWorkNumber = place.address || '';
    } else {
        form.streetWork = place.place_name.split(',')[0] || '';
    }

    // Miasto
    const cityContext = context.find(c => c.id.startsWith('place.'));
    if (cityContext) {
        form.cityWork = cityContext.text;
    } else if (place.place_type.includes('place')) {
        form.cityWork = place.text;
    }

    // Kod pocztowy
    const postcodeContext = context.find(c => c.id.startsWith('postcode.'));
    if (postcodeContext) {
        form.postalWork = postcodeContext.text;
    }

    // Współrzędne
    if (place.center) {
        form.lng = place.center[0];
        form.lat = place.center[1];
    }

    // Jeśli nie ma kodu pocztowego w context, spróbuj wyciągnąć z place_name
    if (!form.postalWork && place.place_name) {
        const postcodeMatch = place.place_name.match(/\d{2}-\d{3}/);
        if (postcodeMatch) {
            form.postalWork = postcodeMatch[0];
        }
    }

    // Jeśli pola są puste, dodaj -
    if (!form.streetWorkNumber) {
        form.streetWorkNumber = '-';
    }
    if (!form.postalWork) {
        form.postalWork = '-';
    }
};

// Nasłuchuj na zmiany countryWork, aby zainicjalizować mapę
watch(() => form.countryWork, (newVal) => {
    if (newVal) {
        if (!map.value) {
            setTimeout(() => {
                initializeMap();
            }, 100);
        } else if (geocoder.value) {
            // Aktualizuj restrykcje kraju w istniejącym geocoderze
            geocoder.value.setCountries(newVal.countryCode?.toLowerCase() || 'pl');
        }
    } else if (!newVal && map.value) {
        // Usuń mapę gdy kraj został wyczyszczony
        map.value.remove();
        map.value = null;
        geocoder.value = null;
        if (marker.value) {
            marker.value.remove();
            marker.value = null;
        }
        if (geocoderContainer.value) {
            geocoderContainer.value.innerHTML = '';
        }
    }
});

// Sprawdzenie czy powinny być wyświetlane pytania (form.cv jest 2 lub 3)
const shouldShowQuestions = computed(() => {
    return form.cv.some(item => item.id === 2 || item.id === 3);
});

// Obserwuje zmiany w form.cv, aby usunąć pytania gdy nie ma CV typu 2 lub 3
watch(() => form.cv, (newValue) => {
    if (!newValue.some(item => item.id === 2 || item.id === 3)) {
        form.questions = [];
    }
}, { deep: true });

// Funkcja do przełączania doświadczenia
// Logika: NIE (wyłączony) = experiences[1] (drugi element), TAK (włączony) = experiences[0] (pierwszy element)
const toggleExperience = () => {
    if (isExperienceEnabled.value) {
        // Gdy jest włączony (pierwszy element), ustaw na wyłączony (drugi element)
        form.experience = props.experiences && props.experiences.length > 1 ? props.experiences[1] : '';
    } else {
        // Gdy jest wyłączony (drugi element lub pusty), ustaw na włączony (pierwszy element)
        form.experience = props.experiences && props.experiences.length > 0 ? props.experiences[0] : '';
    }
};

// Computed do sprawdzania czy doświadczenie jest włączone (wymagane)
// Włączone = pierwszy element z tablicy experiences
const isExperienceEnabled = computed(() => {
    return form.experience &&
        form.experience.value &&
        props.experiences &&
        props.experiences.length > 0 &&
        form.experience.value === props.experiences[0].value;
});

const selectedAddressDisplay = computed(() => {
    if (!form.cityWork) return '';

    let parts = [];
    if (form.streetWork && form.streetWork !== '-') {
        let streetStr = form.streetWork;
        if (form.streetWorkNumber && form.streetWorkNumber !== '-') {
            streetStr += ' ' + form.streetWorkNumber;
        }
        parts.push(streetStr);
    }

    let cityParts = [];
    if (form.postalWork && form.postalWork !== '-') cityParts.push(form.postalWork);
    if (form.cityWork && form.cityWork !== '-') cityParts.push(form.cityWork);

    if (cityParts.length > 0) {
        parts.push(cityParts.join(' '));
    }

    return parts.join(', ');
});

onMounted(async () => {
    // Ustaw drugi element jako domyślny dla experience (Niewymagane/Bez doświadczenia)
    if (!form.experience && props.experiences && props.experiences.length > 1) {
        form.experience = props.experiences[1];
    }

    if (form.workingMode && form.workingMode.length > 0) {
        workingModeSelect.value = form.workingMode;
    }

    if (form.typeOfContract && form.typeOfContract.length > 0) {
        typesOfContractSelect.value = form.typeOfContract;
    }

    if (form.paySystem && form.paySystem.length > 0) {
        paySystemSelect.value = form.paySystem;
    }

    // Inicjalizacja daySelect
    if (form.days && form.days.length > 0) {
        daySelect.value = form.days;
    }

    if (form.offer && form.offer.length > 0) {
        offerSelect.value = form.offer;
    }

    if (form.welcome && form.welcome.length > 0) {
        welcomeSelect.value = form.welcome;
    }

    if (form.wait && form.wait.length > 0) {
        waitSelect.value = form.wait;
    }

    if (form.payoutMode && form.payoutMode.name) {
        payoutModeSelect.value = form.payoutMode.name;
    }

    if (form.workLoad && form.workLoad.name) {
        workLoadSelect.value = form.workLoad.name;
    }

    // Załaduj podkategorie, zawody i stanowiska jeśli projekt ma je wypełnione
    if (form.category && (form.category.value || form.category.id)) {
        try {
            const categoryId = form.category.value || form.category.id;
            optionsSubCategory.value = (await axios.get(route('getChildsCategory', categoryId))).data;
        } catch (error) {
            console.error(__('translate.errorLoadingSubcategories'), error);
        }
    }

    if (form.categorySub && (form.categorySub.value || form.categorySub.id)) {
        try {
            const subCategoryId = form.categorySub.value || form.categorySub.id;
            optionsProfession.value = (await axios.get(route('getChildsCategory', subCategoryId))).data;
        } catch (error) {
            console.error(__('translate.errorLoadingProfessions'), error);
        }
    }

    if (form.profession && (form.profession.value || form.profession.id)) {
        try {
            const professionId = form.profession.value || form.profession.id;
            optionsPosition.value = (await axios.get(route('getChildsCategory', professionId))).data;

            // Inicjalizacja quickSearch
            quickSearch.value = form.position || form.profession;

            // Dociągnij detale (obowiązki)
            isFetchingDetails.value = true;
            const profDetails = await axios.get(route('projects.category-details', professionId));
            if (!form.profession.detailprojects) {
                form.profession.detailprojects = [];
            }
            form.profession.detailprojects = profDetails.data.detailprojects || [];

            if (form.position && (form.position.value || form.position.id)) {
                const positionId = form.position.value || form.position.id;
                const posDetails = await axios.get(route('projects.category-details', positionId));
                if (!form.position.detailprojects) {
                    form.position.detailprojects = [];
                }
                form.position.detailprojects = posDetails.data.detailprojects || [];
            }
        } catch (error) {
            console.error(__('translate.errorLoadingPositions'), error);
        } finally {
            isFetchingDetails.value = false;
        }
    }

    // Inicjalizacja mapy jeśli jest wybrany kraj pracy
    if (form.countryWork && form.countryWork.name) {
        setTimeout(() => {
            initializeMap();

            // Pokaż zapisaną lokalizację ze współrzędnych z bazy - ponowne geokodowanie adresu tekstowego
            // przy niejednoznacznych nazwach miejscowości (np. "Wola") trafiało w inne miejsce
            const lat = parseFloat(form.lat);
            const lng = parseFloat(form.lng);
            if (map.value && Number.isFinite(lat) && Number.isFinite(lng)) {
                map.value.jumpTo({ center: [lng, lat], zoom: 14 });

                if (marker.value) {
                    marker.value.remove();
                }
                marker.value = new mapboxgl.Marker({ color: '#0A2C5C' })
                    .setLngLat([lng, lat])
                    .addTo(map.value);
            }
        }, 300);
    }
});

</script>

<template>
    <AppLayout :title="__('translate.updateProject')">
        <div class="py-6 bg-gray-50 min-h-screen">
            <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                <!-- Nagłówek z linkiem wstecz -->
                <div class="mb-6">
                    <Link
                        :href="route('projects.show', props.project.id)"
                        class="inline-flex items-center text-[#e31e24] hover:text-red-700 font-semibold text-xs uppercase tracking-wider transition-colors"
                    >
                        <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4 mr-2" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 19l-7-7m0 0l7-7m-7 7h18"/>
                        </svg>
                        {{ __('translate.backButton') }}
                    </Link>
                </div>

                <!-- Tytuł -->
                <div class="mb-6">
                    <h1 class="text-3xl font-bold text-gray-900">
                        {{ __('translate.updateProject') }}
                    </h1>
                </div>

                <!-- Wskaźnik kroków -->
                <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-6 mb-6">
                    <div class="flex items-start justify-between w-full">
                        <div
                            v-for="step in totalSteps"
                            :key="step"
                            @click="goToStep(step)"
                            class="flex-1 cursor-pointer relative"
                        >
                            <div class="flex items-center w-full">
                                <div class="flex flex-col items-center w-full">
                                    <div
                                        class="w-12 h-12 rounded-full flex items-center justify-center font-black transition-all z-10 relative"
                                        :class="currentStep >= step ? 'bg-[#0A2C5C] text-white shadow-lg shadow-blue-900/20' : 'bg-gray-100 text-gray-400'"
                                    >
                                        {{ step }}
                                    </div>
                                    <div class="mt-4 text-[10px] text-center font-black px-2 leading-tight uppercase tracking-widest">
                                        <span v-if="step === 1" v-html="__('translate.stepBasicInfo')"></span>
                                        <span v-else-if="step === 2" v-html="__('translate.stepEmploymentConditions')"></span>
                                        <span v-else-if="step === 3" v-html="__('translate.stepRequirementsBenefits')"></span>
                                    </div>
                                </div>

                                <!-- Linia łącząca -->
                                <div
                                    v-if="step < totalSteps"
                                    class="absolute top-6 left-1/2 w-full h-px transition-all -z-0"
                                    :class="currentStep > step ? 'bg-[#00a0e3]' : 'bg-gray-200'"
                                    style="transform: translateY(-50%);"
                                ></div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Formularz -->
                <form @submit.prevent="submitProject">
                    <!-- Blokada edycji: termin i pola, których nie można zmienić -->
                    <div v-if="fieldsLocked" class="mb-8 p-5 bg-amber-50 border border-amber-200 rounded-2xl space-y-1">
                        <p v-if="editableUntilText" class="text-[10px] font-black text-amber-900 uppercase tracking-widest">{{ __('projectLock.editableUntil', { date: editableUntilText }) }}</p>
                        <p class="text-xs font-medium text-amber-900">{{ __('projectLock.lockedFieldsInfo') }}</p>
                    </div>

                    <!-- KROK 1: Podstawowe informacje -->
                    <div v-show="currentStep === 1" class="space-y-8">
                        <!-- Wybór typu CV -->
                        <div class="bg-white rounded-[3rem] shadow-xl shadow-blue-900/5 border border-gray-100 p-10">
                            <div class="flex items-center gap-4 mb-8">
                                <h2 class="text-[10px] font-black text-[#0A2C5C] uppercase tracking-[0.2em]">{{ __('translate.cv') }}*</h2>
                                <div class="h-px flex-1 bg-gray-100"></div>
                            </div>

                            <div class="text-center mb-10">
                                <p class="text-xs font-bold text-gray-400 uppercase tracking-widest">{{ __('translate.cvTypeDescription') }}</p>
                            </div>

                            <!-- Karty wyboru typu CV -->
                            <div class="grid grid-cols-1 md:grid-cols-3 gap-6 mb-10" v-if="cvs">
                                <div
                                    v-for="cv in cvs"
                                    :key="cv.id"
                                    @click="toggleCvType(cv)"
                                    class="border border-gray-100 rounded-[2.5rem] p-8 cursor-pointer transition-all duration-300 hover:shadow-xl hover:shadow-blue-900/5 hover:-translate-y-1"
                                    :class="form.cv.some(item => item.id === cv.id) ? 'bg-[#0A2C5C] border-transparent shadow-lg shadow-blue-900/20' : 'bg-gray-50/50'"
                                >
                                    <div class="flex flex-col items-center text-center">
                                        <div
                                            class="w-20 h-20 rounded-3xl flex items-center justify-center mb-6 transition-all border-2"
                                            :class="form.cv.some(item => item.id === cv.id) ? 'bg-white/10 border-white/20' : 'bg-white border-white shadow-sm'"
                                        >
                                            <img v-if="cv.id === 1" class="w-10 h-10" src="/images/icons/recruit/klasyczne_cv.png" alt="cv">
                                            <img v-else-if="cv.id === 2" class="w-10 h-10" src="/images/icons/recruit/video_cv.png" alt="video_cv">
                                            <img v-else-if="cv.id === 3" class="w-10 h-10" src="/images/icons/recruit/audio_cv.png" alt="audio_cv">
                                        </div>
                                        <h3 class="font-black text-sm uppercase tracking-widest mb-4" :class="form.cv.some(item => item.id === cv.id) ? 'text-white' : 'text-gray-900'">{{ cv.name }}</h3>

                                        <div class="relative flex items-center justify-center">
                                            <div class="h-6 w-6 rounded-lg border-2 transition-all flex items-center justify-center"
                                                 :class="form.cv.some(item => item.id === cv.id) ? 'bg-white border-transparent' : 'bg-white border-gray-200'">
                                                <svg v-if="form.cv.some(item => item.id === cv.id)" class="w-4 h-4 text-[#0A2C5C]" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="4" d="M5 13l4 4L19 7" /></svg>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            <InputError :message="form.errors.cv" class="mt-2 text-center text-[10px] font-black uppercase tracking-widest"/>

                            <!-- Pole KRAZ -->
                            <div class="mt-10 p-8 bg-white rounded-[2.5rem] border border-gray-100">
                                <div class="flex items-center gap-4 mb-6">
                                    <h3 class="text-[10px] font-black text-[#0A2C5C] uppercase tracking-[0.2em]">{{ __('translate.kraz') }}</h3>
                                    <div class="h-px flex-1 bg-gray-100"></div>
                                </div>
                                <div class="max-w-md">
                                    <TextInput
                                        id="kraz"
                                        v-model="form.kraz"
                                        type="text"
                                        class="mt-1 block w-full"
                                        :placeholder="__('translate.kraz_placeholder')"
                                        maxlength="6"
                                    />
                                    <InputError :message="form.errors.kraz" class="mt-2 text-[10px] font-black uppercase tracking-widest" />
                                </div>
                            </div>

                            <!-- Pole is_active -->
                            <div class="mt-10 p-8 bg-blue-50/50 rounded-[2.5rem] border border-blue-100/50">
                                <div class="flex items-start gap-6">
                                    <label class="group/check flex items-center cursor-pointer mt-1">
                                        <div class="relative flex items-center justify-center">
                                            <input
                                                type="checkbox"
                                                id="is_active"
                                                v-model="form.is_active"
                                                class="peer sr-only"
                                            />
                                            <div class="h-8 w-8 rounded-xl border-2 border-white bg-white shadow-sm transition-all peer-checked:bg-[#0A2C5C] peer-checked:border-transparent flex items-center justify-center group-hover/check:scale-105">
                                                <svg class="w-5 h-5 text-white opacity-0 peer-checked:opacity-100 transition-opacity" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="3" d="M5 13l4 4L19 7" /></svg>
                                            </div>
                                        </div>
                                    </label>
                                    <div>
                                        <label for="is_active" class="block text-sm font-black text-[#0A2C5C] uppercase tracking-tight cursor-pointer">{{ __('translate.projectIsActive') }}</label>
                                        <p class="text-xs font-bold text-gray-400 uppercase tracking-tight mt-1">
                                            {{ __('translate.projectIsActiveDescription') }}
                                        </p>
                                    </div>
                                </div>
                                <InputError :message="form.errors.is_active" class="mt-4 text-[10px] font-black uppercase tracking-widest"/>
                            </div>

                            <!-- Pytania do CV video/audio -->
                            <div class="mt-10" v-if="shouldShowQuestions">
                                <div class="p-8 bg-blue-50/50 rounded-[2.5rem] border border-blue-100/50 mb-8">
                                    <h3 class="text-sm font-black text-[#0A2C5C] uppercase tracking-tight">{{ __('translate.questionsInfo') }}</h3>
                                    <p class="text-xs font-bold text-gray-400 uppercase tracking-tight mt-1">
                                        {{ __('translate.questionsDescription') }}
                                    </p>
                                </div>
                                <QuestionForm v-model="form.questions" :error="form.errors" />
                            </div>
                        </div>

                        <!-- Kategoria z obowiązkami w 2 kolumnach -->
                        <div class="bg-white rounded-[2rem] md:rounded-[3rem] shadow-xl shadow-blue-900/5 border border-gray-100 p-6 md:p-10">
                            <div class="flex items-center gap-4 mb-6 md:mb-8">
                                <h2 class="text-[10px] font-black text-[#0A2C5C] uppercase tracking-[0.2em]">{{ __('translate.categorySection') }}*</h2>
                                <div class="h-px flex-1 bg-gray-100"></div>
                            </div>

                            <!-- Szybkie wyszukiwanie -->
                            <div class="mb-8 md:mb-12">
                                <div class="bg-gradient-to-br from-[#0A2C5C] to-[#1a4a8e] rounded-[2rem] md:rounded-[2.5rem] p-6 md:p-10 shadow-2xl shadow-blue-900/20 relative group opacity-60 grayscale-[20%]">
                                    <!-- Dekoracyjne tło -->
                                    <div class="absolute top-0 right-0 -mt-10 -mr-10 w-24 h-24 md:w-40 md:h-40 bg-white/5 rounded-full blur-2xl md:blur-3xl group-hover:bg-white/10 transition-colors duration-700"></div>
                                    <div class="absolute bottom-0 left-0 -mb-10 -ml-10 w-24 h-24 md:w-40 md:h-40 bg-[#00a0e3]/10 rounded-full blur-2xl md:blur-3xl"></div>

                                    <div class="relative z-10">
                                        <div class="flex flex-col md:flex-row md:items-center justify-between gap-4 md:gap-6 mb-6 md:mb-8">
                                            <div>
                                                <h3 class="text-white text-base md:text-xl font-black uppercase tracking-widest mb-1 md:mb-2">
                                                    {{ __('translate.quick_position_search') || 'Szybkie wyszukiwanie' }}
                                                </h3>
                                                <p class="text-blue-200 text-[10px] md:text-xs font-medium tracking-wide leading-relaxed">
                                                    {{ __('translate.quick_position_desc') || 'Zacznij wpisywać nazwę stanowiska, a we we wszystkich branżach i zawodach.' }}
                                                </p>
                                            </div>
                                            <div class="hidden md:block">
                                                <div class="w-12 h-12 rounded-2xl bg-white/10 flex items-center justify-center backdrop-blur-sm border border-white/10">
                                                    <svg class="w-6 h-6 text-[#00a0e3]" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                                                    </svg>
                                                </div>
                                            </div>
                                        </div>

                                        <div class="relative">
                                            <multiselect
                                                v-model="quickSearch"
                                                :options="allPositionsOptions"
                                                :disabled="true"
                                                @select="onQuickSearchSelect"
                                                @search-change="onSearchChange"
                                                :internal-search="false"
                                                :loading="isLoadingPositions || isFetchingDetails"
                                                track-by="id"
                                                label="name"
                                                :placeholder="__('translate.search_position_placeholder') || 'Wpisz np. Spawacz, Kierowca, Kucharz...'"
                                                :selectLabel="''"
                                                :selectedLabel="''"
                                                :deselectLabel="''"
                                                class="quick-search-multiselect"
                                            >
                                                <template #noOptions>
                                                    <span class="text-xs font-bold uppercase tracking-widest p-4 block text-gray-500 italic">
                                                        {{ __('translate.type_min_chars') || 'Zacznij wpisywać nazwę (min. 2 znaki)...' }}
                                                    </span>
                                                </template>

                                                <template #noResult>
                                                    <span class="text-xs font-bold uppercase tracking-widest p-4 block text-gray-500 italic">
                                                        {{ __('translate.no_position_found') || 'Nie znaleziono takiego stanowiska' }}
                                                    </span>
                                                </template>
                                                <template #option="{ option }">
                                                    <div class="flex flex-col py-0.5">
                                                        <span class="text-[11px] md:text-xs font-bold text-[#0A2C5C] leading-tight">{{ option.name }}</span>
                                                        <span v-if="option.path && option.path.length > 0" class="text-[9px] text-gray-400 font-medium lowercase tracking-wider mt-0.5">
                                                            {{ option.path.map(p => p.name).join(' > ') }}
                                                        </span>
                                                    </div>
                                                </template>
                                            </multiselect>
                                            <div class="mt-3">
                                                <button v-if="false" @click="isReporting = !isReporting" type="button" class="text-[10px] font-black text-blue-200 hover:text-white uppercase tracking-widest transition-colors flex items-center gap-1">
                                                    <svg xmlns="http://www.w3.org/2000/svg" class="w-3 h-3" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="3" d="M12 4v16m8-8H4" /></svg>
                                                    {{ __('translate.not_found_position') }}
                                                </button>

                                                <div v-if="isReporting" class="mt-3 p-4 bg-white/10 backdrop-blur-md rounded-2xl border border-white/10 animate-fade-in">
                                                    <div class="flex flex-col sm:flex-row gap-2">
                                                        <input
                                                            v-model="missingName"
                                                            type="text"
                                                            class="flex-1 bg-white/10 border-2 border-white/10 rounded-xl px-3 py-2 text-xs font-bold !text-blue-200 placeholder:text-blue-200 focus:border-[#00a0e3] focus:ring-0 outline-none transition-all"
                                                            :placeholder="__('translate.position_name_placeholder')"
                                                        >
                                                        <button
                                                            @click="submitMissingPosition"
                                                            :disabled="isLoading || !missingName"
                                                            class="bg-[#00a0e3] text-white px-4 py-2 rounded-xl text-[10px] font-black uppercase tracking-widest hover:bg-blue-400 disabled:opacity-50 transition-all shadow-lg shadow-blue-500/20 whitespace-nowrap"
                                                        >
                                                            {{ isLoading ? '...' : __('translate.support_send') }}
                                                        </button>
                                                    </div>
                                                    <p v-if="statusMessage" class="mt-2 text-[10px] font-black uppercase tracking-widest" :class="isError ? 'text-red-400' : 'text-green-400'">
                                                        {{ statusMessage }}
                                                    </p>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <!-- Sekcja ukryta - Branża/Zawód (stare multiselecty) -->
                            <div class="hidden">
                                <div class="grid grid-cols-1 lg:grid-cols-2 gap-10">
                                    <!-- Lewa kolumna - kategorie -->
                                    <div class="space-y-6">
                                        <div>
                                            <InputLabel :value="__('translate.category') + '*'" class="text-[10px] font-black text-gray-400 uppercase tracking-widest mb-2" />
                                            <multiselect
                                                :disabled="true"
                                                :selectLabel="''"
                                                :selectGroupLabel="''"
                                                :selectedLabel="''"
                                                :deselectLabel="''"
                                                track-by="value"
                                                label="name"
                                                :placeholder="__('translate.placeholder')"
                                                v-model="form.category" :options="optionsCategory"
                                                class="custom-multiselect">
                                                <template #noResult>
                                                    <span>{{__('translate.noOptions')}}</span>
                                                </template>
                                                <template #noOptions>
                                                    <span>{{__('translate.noResult')}}</span>
                                                </template>
                                            </multiselect>
                                            <InputError :message="form.errors.category" class="mt-2 text-[10px] font-black uppercase tracking-widest"/>
                                        </div>

                                        <div>
                                            <InputLabel :value="__('translate.subcategory') + '*'" class="text-[10px] font-black text-gray-400 uppercase tracking-widest mb-2" />
                                            <multiselect
                                                :disabled="true"
                                                :selectLabel="''"
                                                :selectGroupLabel="''"
                                                :selectedLabel="''"
                                                :deselectLabel="''"
                                                :noOptions="__('translate.noOptions')"
                                                :noResult="__('translate.noResult')"
                                                track-by="value"
                                                label="name"
                                                :placeholder="__('translate.placeholder')"
                                                v-model="form.categorySub" :options="optionsSubCategory"
                                                class="custom-multiselect">
                                                <template #noResult>
                                                    <span>{{__('translate.noOptions')}}</span>
                                                </template>
                                                <template #noOptions>
                                                    <span>{{__('translate.noResult')}}</span>
                                                </template>
                                            </multiselect>
                                            <InputError :message="form.errors.categorySub" class="mt-2 text-[10px] font-black uppercase tracking-widest"/>
                                        </div>

                                        <div>
                                            <InputLabel :value="__('translate.profession') + '*'" class="text-[10px] font-black text-gray-400 uppercase tracking-widest mb-2" />
                                            <multiselect
                                                :selectLabel="''"
                                                :selectGroupLabel="''"
                                                :selectedLabel="''"
                                                :deselectLabel="''"
                                                :noOptions="__('translate.noOptions')"
                                                :noResult="__('translate.noResult')"
                                                track-by="value"
                                                label="name"
                                                :placeholder="__('translate.placeholder')"
                                                :disabled="true"
                                                v-model="form.profession" :options="optionsProfession"
                                                class="custom-multiselect">
                                                <template #noResult>
                                                    <span>{{__('translate.noOptions')}}</span>
                                                </template>
                                                <template #noOptions>
                                                    <span>{{__('translate.noResult')}}</span>
                                                </template>
                                            </multiselect>
                                            <InputError :message="form.errors.profession" class="mt-2 text-[10px] font-black uppercase tracking-widest"/>
                                        </div>

                                        <div>
                                            <InputLabel :value="__('translate.position')" class="text-[10px] font-black text-gray-400 uppercase tracking-widest mb-2" />
                                            <multiselect
                                                :disabled="true"
                                                :selectLabel="''"
                                                :selectGroupLabel="''"
                                                :selectedLabel="''"
                                                :deselectLabel="''"
                                                :noOptions="__('translate.noOptions')"
                                                :noResult="__('translate.noResult')"
                                                track-by="value"
                                                label="name"
                                                :placeholder="__('translate.placeholder')"
                                                v-model="form.position" :options="optionsPosition"
                                                class="custom-multiselect">
                                                <template #noResult>
                                                    <span>{{__('translate.noOptions')}}</span>
                                                </template>
                                                <template #noOptions>
                                                    <span>{{__('translate.noResult')}}</span>
                                                </template>
                                            </multiselect>
                                            <InputError :message="form.errors.position" class="mt-2 text-[10px] font-black uppercase tracking-widest"/>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <!-- Prawa kolumna - obowiązki (pokazuje się gdy są dostępne) -->
                            <div class="w-full">
                                <div v-if="form.position || form.profession || isFetchingDetails" class="p-0 m-0 w-full">
                                    <div v-if="isFetchingDetails || ((form.position?.detailprojects && Object.keys(form.position.detailprojects).length) || (form.profession?.detailprojects && Object.keys(form.profession.detailprojects).length))" class="w-full">
                                        <div class="bg-blue-50/50 rounded-[2rem] md:rounded-[2.5rem] p-6 md:p-8 border border-blue-100/50">
                                            <!-- Komunikat o wybranym stanowisku -->
                                            <div v-if="isFetchingDetails" class="mb-6 md:mb-8 flex items-center justify-center p-8 bg-blue-50 rounded-3xl border-2 border-dashed border-blue-200">
                                                <div class="flex flex-col items-center gap-4">
                                                    <div class="w-12 h-12 border-4 border-blue-200 border-t-blue-600 rounded-full animate-spin"></div>
                                                    <p class="text-xs font-black text-blue-600 uppercase tracking-widest">{{ __('translate.loading_details') || 'Wczytywanie szczegółów...' }}</p>
                                                </div>
                                            </div>

                                            <div v-else-if="form.position?.name" class="mb-6 md:mb-8 flex flex-col sm:flex-row items-start sm:items-center gap-4 bg-[#0A2C5C] text-white p-5 md:p-6 rounded-3xl shadow-lg shadow-blue-900/10 opacity-75">
                                                <div class="w-10 h-10 md:w-12 md:h-12 rounded-2xl bg-white/10 flex items-center justify-center flex-shrink-0">
                                                    <svg class="w-5 h-5 md:w-6 md:h-6 text-[#00a0e3]" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                                                    </svg>
                                                </div>
                                                <div>
                                                    <p class="text-[10px] font-black text-blue-300 uppercase tracking-[0.2em] mb-1 leading-none">
                                                        {{ __('translate.selectedPosition') || 'Wybrane stanowisko' }}
                                                    </p>
                                                    <h4 class="text-xs md:text-base font-black uppercase tracking-widest leading-tight">
                                                        {{ form.position?.name }}
                                                        <span class="block sm:inline text-blue-400 font-medium sm:ml-2 text-[10px] md:text-xs normal-case tracking-normal">({{ form.profession?.name }})</span>
                                                    </h4>
                                                </div>
                                            </div>

                                            <div v-if="!isFetchingDetails" class="flex flex-col sm:flex-row sm:items-center justify-between mb-6 gap-4">
                                                <h3 class="text-[10px] font-black text-[#0A2C5C] uppercase tracking-widest">{{ __('translate.detailProjects') }}*</h3>
                                                <div class="flex gap-4">
                                                    <button type="button" @click="addAll()" class="text-[10px] font-black text-[#00a0e3] hover:text-blue-700 uppercase tracking-widest transition-colors">
                                                        {{ __('translate.selectAll') }}
                                                    </button>
                                                    <button v-if="form.detailProjects.length" type="button" @click="zeroAll()" class="text-[10px] font-black text-gray-400 hover:text-gray-600 uppercase tracking-widest transition-colors">
                                                        {{ __('translate.clear') }}
                                                    </button>
                                                </div>
                                            </div>

                                            <!-- Search for Duties -->
                                            <div class="mb-6 relative group">
                                                <div class="absolute inset-y-0 left-0 pl-4 flex items-center pointer-events-none">
                                                    <svg class="h-4 w-4 text-blue-400 group-focus-within:text-[#00a0e3] transition-colors" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                                                    </svg>
                                                </div>
                                                <input
                                                    v-model="dutyFilter"
                                                    type="text"
                                                    :placeholder="__('translate.search') + '...'"
                                                    class="w-full pl-11 pr-12 py-3 bg-white border-2 border-blue-50 rounded-2xl text-xs font-bold text-[#0A2C5C] placeholder:text-blue-300 focus:border-[#00a0e3] focus:ring-0 transition-all outline-none"
                                                />
                                                <button
                                                    v-if="dutyFilter"
                                                    @click="dutyFilter = ''"
                                                    type="button"
                                                    class="absolute inset-y-0 right-0 pr-4 flex items-center text-gray-400 hover:text-red-500 transition-colors"
                                                >
                                                    <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                                                    </svg>
                                                </button>
                                            </div>

                                            <div class="grid grid-cols-1 md:grid-cols-2 gap-3 md:gap-4 max-h-[500px] md:max-h-[600px] overflow-y-auto pr-2 custom-scrollbar">
                                                <div v-for="detail in filteredDuties" :key="detail.id"
                                                     class="group/item flex items-start gap-3 md:gap-4 bg-white/50 rounded-2xl p-3 md:p-4 border border-white hover:bg-white hover:shadow-md transition-all cursor-pointer">
                                                    <label class="group/check flex items-start cursor-pointer flex-1">
                                                        <div class="relative flex items-center justify-center mt-0.5">
                                                            <input
                                                                type="checkbox" :id="'detailProjects-'+detail.id" v-model="form.detailProjects"
                                                                :value="detail.id"
                                                                class="peer sr-only"
                                                            />
                                                            <div class="h-5 w-5 rounded-lg border-2 border-gray-100 bg-white transition-all peer-checked:bg-[#0A2C5C] peer-checked:border-transparent flex items-center justify-center">
                                                                <svg class="w-3.5 h-3.5 text-white opacity-0 peer-checked:opacity-100 transition-opacity" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="4" d="M5 13l4 4L19 7" /></svg>
                                                            </div>
                                                        </div>
                                                        <span class="ml-3 text-[11px] md:text-xs font-bold text-gray-600 uppercase tracking-tight leading-snug group-hover/check:text-[#0A2C5C] transition-colors">{{detail.name[usePage().props.language]}}</span>
                                                    </label>
                                                </div>
                                            </div>
                                            <InputError :message="form.errors.detailProjects" class="mt-4 text-[10px] font-black uppercase tracking-widest"/>
                                        </div>
                                    </div>
                                    <div v-else class="flex flex-col items-center justify-center bg-gray-50/50 rounded-[2.5rem] border-2 border-dashed border-gray-200 p-12 text-center h-full">
                                        <div class="w-16 h-16 bg-white rounded-2xl flex items-center justify-center mb-4 shadow-sm border border-gray-100">
                                            <svg class="w-20 h-20 text-gray-200" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4"></path>
                                            </svg>
                                        </div>
                                        <p class="text-xs font-black text-gray-400 uppercase tracking-widest leading-relaxed max-w-[200px]">{{ __('translate.noDetailProjects') || 'Brak zdefiniowanych obowiązków' }}</p>
                                        <InputError :message="form.errors.detailProjects" class="mt-4 text-[10px] font-black uppercase tracking-widest"/>
                                    </div>
                                </div>

                                <!-- Placeholder gdy nic nie wybrano -->
                                <div v-else class="flex flex-col items-center justify-center bg-gray-50/50 rounded-[2.5rem] border-2 border-dashed border-gray-200 p-12 text-center h-full">
                                    <div class="w-16 h-16 bg-white rounded-2xl flex items-center justify-center mb-4 shadow-sm border border-gray-100">
                                        <svg class="w-20 h-20 text-gray-200" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" /><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z" /></svg>
                                    </div>
                                    <p class="text-xs font-black text-gray-400 uppercase tracking-widest leading-relaxed max-w-[200px]">{{ __('translate.selectPositionToSeeDetails') }}</p>
                                </div>
                            </div>
                        </div>

                        <!-- Zasięg publikacji i firma zewnętrzna -->
                        <div class="bg-white rounded-[3rem] shadow-xl shadow-blue-900/5 border border-gray-100 p-10 mb-8 text-[#0A2C5C]">
                            <div class="flex items-center gap-4 mb-8">
                                <h2 class="text-[10px] font-black text-[#0A2C5C] uppercase tracking-[0.2em]">{{ __('translate.CountryPublish') }}*</h2>
                                <div class="h-px flex-1 bg-gray-100"></div>
                            </div>

                            <p class="text-[11px] font-bold text-gray-400 mb-8 leading-relaxed max-w-2xl italic">
                                {{ __('translate.CountryPublishDesc') }}
                            </p>

                            <div class="grid grid-cols-1 md:grid-cols-2 gap-12">
                                <div class="space-y-4">
                                    <label class="flex items-center group cursor-pointer">
                                        <div class="relative flex items-center justify-center">
                                            <input type="checkbox" v-model="publicationReach.all" @change="toggleReach('all')" class="peer sr-only" />
                                            <div class="h-6 w-6 rounded-lg border-2 border-gray-200 bg-white transition-all peer-checked:bg-[#0A2C5C] peer-checked:border-transparent flex items-center justify-center">
                                                <svg class="w-4 h-4 text-white opacity-0 peer-checked:opacity-100 transition-opacity fill-current" viewBox="0 0 20 20"><path fill-rule="evenodd" d="M16.707 5.293a1 1 0 010 1.414l-8 8a1 1 0 01-1.414 0l-4-4a1 1 0 011.414-1.414L8 12.586l7.293-7.293a1 1 0 011.414 0z" clip-rule="evenodd" /></svg>
                                            </div>
                                        </div>
                                        <span class="ml-4 text-[12px] font-black uppercase tracking-widest">{{ __('translate.WholeWorld') }}</span>
                                    </label>

                                    <div class="pl-10 space-y-4 pt-2">
                                        <label v-for="(label, key) in {
                                            eu: 'EU_EOG_CH',
                                            europe: 'Europe',
                                            asia: 'Asia',
                                            africa: 'Africa',
                                            north_america: 'NorthAmerica',
                                            south_america: 'SouthAmerica',
                                            australia: 'Australia'
                                        }" :key="key" class="flex items-center group cursor-pointer">
                                            <div class="relative flex items-center justify-center">
                                                <input type="checkbox" v-model="publicationReach[key]" @change="toggleReach(key)" class="peer sr-only" />
                                                <div class="h-5 w-5 rounded-lg border-2 border-gray-200 bg-white transition-all peer-checked:bg-[#00a0e3] peer-checked:border-transparent flex items-center justify-center">
                                                    <svg class="w-3 h-3 text-white opacity-0 peer-checked:opacity-100 transition-opacity fill-current" viewBox="0 0 20 20"><path fill-rule="evenodd" d="M16.707 5.293a1 1 0 010 1.414l-8 8a1 1 0 01-1.414 0l-4-4a1 1 0 011.414-1.414L8 12.586l7.293-7.293a1 1 0 011.414 0z" clip-rule="evenodd" /></svg>
                                                </div>
                                            </div>
                                            <span class="ml-4 text-[10px] font-black uppercase tracking-widest text-gray-500 group-hover:text-[#0A2C5C] transition-colors">{{ __('translate.' + label) }}</span>
                                        </label>
                                    </div>

                                    <div class="pt-6">
                                        <button
                                            type="button"
                                            @click="showSpecificMarkets = !showSpecificMarkets"
                                            class="text-[10px] font-black text-[#00a0e3] hover:underline uppercase tracking-widest"
                                        >
                                            {{ __('translate.ChooseSpecificMarkets') }}
                                        </button>
                                    </div>
                                </div>

                                <div v-if="showSpecificMarkets || form.country.length > 0">
                                    <InputLabel :value="__('translate.MarketLabel') + '*'" class="text-[10px] font-black text-gray-400 uppercase tracking-widest mb-2" />
                                    <multiselect
                                        group-values="elements" group-label="group"
                                        :group-select="true"
                                        :selectLabel="''"
                                        :selectGroupLabel="''"
                                        :selectedLabel="''"
                                        :deselectLabel="''"
                                        track-by="name"
                                        :multiple="true"
                                        label="name"
                                        :placeholder="__('translate.placeholder')"
                                        v-model="form.country" :options="optionsCountry"
                                        class="custom-multiselect">
                                        <template #noResult>
                                            <span>{{__('translate.noOptions')}}</span>
                                        </template>
                                        <template #noOptions>
                                            <span>{{__('translate.noResult')}}</span>
                                        </template>
                                    </multiselect>
                                    <InputError :message="form.errors.country" class="mt-2 text-[10px] font-black uppercase tracking-widest"/>
                                </div>

                                <div v-if="externalCompanies && externalCompanies.length > 0">
                                    <InputLabel :value="__('translate.externalCompany')" class="text-[10px] font-black text-gray-400 uppercase tracking-widest mb-2" />
                                    <multiselect
                                        :selectLabel="''"
                                        :selectGroupLabel="''"
                                        :selectedLabel="''"
                                        :deselectLabel="''"
                                        track-by="id"
                                        label="name"
                                        :placeholder="__('translate.placeholder')"
                                        v-model="form.external_company_id"
                                        :disabled="fieldsLocked"
                                        :options="externalCompanies"
                                        class="custom-multiselect">
                                        <template #noResult>
                                            <span>{{__('translate.noOptions')}}</span>
                                        </template>
                                        <template #noOptions>
                                            <span>{{__('translate.noResult')}}</span>
                                        </template>
                                    </multiselect>
                                    <InputError :message="form.errors.external_company_id" class="mt-2 text-[10px] font-black uppercase tracking-widest"/>
                                </div>
                            </div>
                        </div>

                        <!-- Lokalizacja -->
                        <div class="bg-white rounded-[3rem] shadow-xl shadow-blue-900/5 border border-gray-100 p-10 mb-8">
                            <div class="flex items-center gap-4 mb-8">
                                <h2 class="text-[10px] font-black text-[#0A2C5C] uppercase tracking-[0.2em]">{{ __('translate.locationLabel') }}*</h2>
                                <div class="h-px flex-1 bg-gray-100"></div>
                            </div>

                            <div>
                                <InputLabel :value="__('translate.Country') + '*'" class="text-[10px] font-black text-gray-400 uppercase tracking-widest mb-2" />
                                <multiselect
                                    group-values="elements" group-label="group"
                                    :group-select="false"
                                    :selectLabel="__('translate.selectLabel')"
                                    :selectGroupLabel="__('translate.selectGroupLabel')"
                                    :selectedLabel="__('translate.selectedLabel')"
                                    :deselectLabel="__('translate.deselectLabel')"
                                    track-by="name"
                                    :multiple="false"
                                    label="name"
                                    @remove="clearCountry"
                                    @update:modelValue="clearCountry"
                                    :placeholder="__('translate.placeholder')"
                                    v-model="form.countryWork" :options="optionsCountry"
                                    :disabled="fieldsLocked"
                                    class="custom-multiselect">
                                    <template #noResult>
                                        <span>{{__('translate.noOptions')}}</span>
                                    </template>
                                    <template #noOptions>
                                        <span>{{__('translate.noResult')}}</span>
                                    </template>
                                </multiselect>
                                <InputError :message="form.errors.countryWork" class="mt-2 text-[10px] font-black uppercase tracking-widest"/>
                            </div>

                            <!-- Mapbox Geocoder (Autocomplete) -->
                            <div v-if="form.countryWork" class="mt-10">
                                <div v-if="fieldsLocked" class="mb-8 p-4 bg-gray-50 border border-gray-100 rounded-2xl flex items-start gap-3">
                                    <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4 mt-0.5 text-gray-400 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16.5 10.5V6.75a4.5 4.5 0 1 0-9 0v3.75m-.75 11.25h10.5a2.25 2.25 0 0 0 2.25-2.25v-6.75a2.25 2.25 0 0 0-2.25-2.25H6.75a2.25 2.25 0 0 0-2.25 2.25v6.75a2.25 2.25 0 0 0 2.25 2.25Z" />
                                    </svg>
                                    <div>
                                        <p class="text-[10px] font-black text-gray-400 uppercase tracking-widest mb-1">{{ __('translate.selected_address') }}</p>
                                        <p class="text-sm font-bold text-[#0A2C5C]">{{ lockedAddress }}</p>
                                        <p class="text-[10px] font-bold text-gray-400 uppercase tracking-widest mt-1">{{ __('projectLock.fieldLocked') }}</p>
                                    </div>
                                </div>
                                <div v-else class="mb-8">
                                    <InputLabel :value="__('translate.searchAddress') + '*'" class="text-[10px] font-black text-[#0A2C5C] uppercase tracking-widest mb-4" />
                                    <div
                                        ref="geocoderContainer"
                                        class="mapbox-geocoder-container rounded-2xl border border-gray-100 bg-gray-50 shadow-sm focus-within:shadow-md transition-all text-[#0A2C5C]"
                                    ></div>
                                    <p class="text-[10px] font-bold text-gray-400 uppercase tracking-tight mt-3">
                                        {{ __('translate.searchAddressDescription') }}
                                    </p>
                                    <div v-if="selectedAddressDisplay" class="mt-4 p-4 bg-[#0A2C5C]/5 border border-[#0A2C5C]/10 rounded-2xl flex items-start gap-3">
                                        <div class="mt-0.5">
                                            <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4 text-[#0A2C5C]" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17.657 16.657L13.414 20.9a1.998 1.998 0 01-2.827 0l-4.244-4.243a8 8 0 1111.314 0z" />
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 11a3 3 0 11-6 0 3 3 0 016 0z" />
                                            </svg>
                                        </div>
                                        <div>
                                            <p class="text-[10px] font-black text-[#0A2C5C] uppercase tracking-widest mb-1">{{ __('translate.selected_address') }}</p>
                                            <p class="text-sm font-bold text-[#0A2C5C]">{{ selectedAddressDisplay }}</p>
                                        </div>
                                    </div>
                                    <InputError v-if="form.errors.streetWork || form.errors.cityWork || form.errors.lat || form.errors.lng"
                                                :message="__('translate.address_required')"
                                                class="mt-2 text-[10px] font-black uppercase tracking-widest"/>
                                </div>

                                <!-- Mapa Mapbox -->
                                <div class="rounded-[2.5rem] overflow-hidden border border-gray-100 mb-8 shadow-xl shadow-blue-900/5" style="height: 400px;">
                                    <div ref="mapContainer" class="w-full h-full"></div>
                                </div>
                            </div>

                            <AddressFieldGroup class="mt-8 bg-gray-50 p-6 rounded-[2rem] border border-dashed border-gray-300" v-if="form.countryWork && !fieldsLocked" :code="form.countryWork?.countryCode"
                                               v-model:street="form.streetWork"
                                               v-model:streetNumber="form.streetWorkNumber"
                                               v-model:postcode="form.postalWork"
                                               v-model:city="form.cityWork"
                            />

                        </div>

                        <!-- Wykształcenie -->
                        <div class="bg-white rounded-[3rem] shadow-xl shadow-blue-900/5 border border-gray-100 p-10 mb-8">
                            <div class="flex items-center gap-4 mb-8">
                                <h2 class="text-[10px] font-black text-[#0A2C5C] uppercase tracking-[0.2em]">{{ __('translate.education') }}</h2>
                                <div class="h-px flex-1 bg-gray-100"></div>
                            </div>
                            <div v-if="educations" class="grid grid-cols-1 md:grid-cols-2 gap-4">
                                <div v-for="education in educations" :key="education.id"
                                     class="flex items-center gap-4 bg-gray-50/50 p-4 rounded-2xl border border-gray-100/50 cursor-pointer transition-all hover:bg-white hover:shadow-md">
                                    <label class="group/check flex items-center cursor-pointer flex-1">
                                        <div class="relative flex items-center justify-center">
                                            <input
                                                type="radio" :id="'education-'+education.id" v-model="form.education"
                                                :value="education.id"
                                                class="peer sr-only"
                                            />
                                            <div class="h-6 w-6 rounded-full border-2 border-white bg-white shadow-sm transition-all peer-checked:border-[#0A2C5C] peer-checked:border-[6px]"></div>
                                        </div>
                                        <span class="text-xs font-black text-gray-500 uppercase tracking-widest leading-tight ml-4">{{education.name}}</span>
                                    </label>
                                </div>
                            </div>
                            <InputError :message="form.errors.education" class="mt-4 text-[10px] font-black uppercase tracking-widest"/>
                        </div>

                        <!-- Przyciski nawigacji -->
                        <div class="flex flex-col md:flex-row md:justify-end items-center gap-4 mt-12 pt-8 border-t border-gray-100">
                            <button
                                type="button"
                                @click="nextStep"
                                :disabled="isValidating"
                                class="w-full md:w-auto inline-flex items-center justify-center gap-3 px-10 py-4 bg-[#0A2C5C] text-white text-[10px] font-black rounded-2xl uppercase tracking-widest hover:bg-[#00a0e3] shadow-lg shadow-blue-900/20 transition-all hover:-translate-y-0.5 disabled:opacity-50"
                            >
                                <svg v-if="isValidating" class="animate-spin h-4 w-4 text-white" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                    <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                                </svg>
                                <span>{{ isValidating ? 'Sprawdzanie...' : __('translate.next') }}</span>
                                <span v-if="!isValidating" class="text-lg leading-none">→</span>
                            </button>
                        </div>
                    </div>

                    <!-- KROK 2: Organizacja pracy i wynagrodzenie -->
                    <div v-show="currentStep === 2">
                        <!-- Rodzaj umowy -->
                        <div class="bg-white rounded-[3rem] shadow-xl shadow-blue-900/5 border border-gray-100 p-10 mb-8">
                            <div class="flex items-center gap-4 mb-8">
                                <h2 class="text-[10px] font-black text-[#0A2C5C] uppercase tracking-[0.2em]">{{ __('translate.contractType') }}*</h2>
                                <div class="h-px flex-1 bg-gray-100"></div>
                            </div>
                            <div v-if="typesOfContract" class="grid grid-cols-1 md:grid-cols-3 gap-4">
                                <div v-for="typeOfContract in typesOfContract" :key="typeOfContract.id"
                                     class="flex items-center gap-4 bg-gray-50/50 p-4 rounded-2xl border border-gray-100/50 cursor-pointer transition-all hover:bg-white hover:shadow-md">
                                    <label class="group/check flex items-center cursor-pointer flex-1">
                                        <div class="relative flex items-center justify-center">
                                            <input
                                                type="checkbox"
                                                :id="'typeOfContract-'+typeOfContract.id"
                                                v-model="form.typeOfContract"
                                                :value="typeOfContract"
                                                class="peer sr-only"
                                            />
                                            <div class="h-6 w-6 rounded-lg border-2 border-white bg-white shadow-sm transition-all peer-checked:bg-[#0A2C5C] peer-checked:border-transparent flex items-center justify-center">
                                                <svg class="w-4 h-4 text-white opacity-0 peer-checked:opacity-100 transition-opacity" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="4" d="M5 13l4 4L19 7" /></svg>
                                            </div>
                                        </div>
                                        <span class="ml-4 text-xs font-black text-gray-500 uppercase tracking-widest group-hover/check:text-[#0A2C5C] transition-colors">{{typeOfContract.name}}</span>
                                    </label>
                                </div>
                            </div>
                            <InputError :message="form.errors.typeOfContract" class="mt-4 text-[10px] font-black uppercase tracking-widest"/>
                        </div>

                        <!-- Wynagrodzenie -->
                        <div class="bg-white rounded-[3rem] shadow-xl shadow-blue-900/5 border border-gray-100 p-10 mb-8">
                            <div class="flex items-center gap-4 mb-8">
                                <h2 class="text-[10px] font-black text-[#0A2C5C] uppercase tracking-[0.2em]">{{ __('translate.salary') }}*</h2>
                                <div class="h-px flex-1 bg-gray-100"></div>
                            </div>

                            <!-- Wynagrodzenie podstawowe -->
                            <div class="grid grid-cols-1 md:grid-cols-3 gap-6 mb-6">
                                <div class="bg-gray-50/50 p-6 rounded-[2rem] border border-gray-100/50">
                                    <InputLabel :value="__('translate.basicSalaryFrom') + '*'" class="text-[10px] font-black text-gray-400 uppercase tracking-widest mb-2" />
                                    <input
                                        id="basicSalaryFrom"
                                        v-model="form.basicSalaryFrom"
                                        :disabled="fieldsLocked"
                                        :title="fieldsLocked ? __('projectLock.fieldLocked') : null"
                                        :class="fieldsLocked ? '!bg-gray-100 !text-gray-400 cursor-not-allowed' : ''"
                                        class="w-full px-5 py-4 text-xs rounded-2xl border-gray-100 bg-white focus:bg-white focus:ring-0 focus:border-[#00a0e3] transition-all font-bold tracking-widest uppercase"
                                        type="number"
                                        step="0.01"
                                        :placeholder="__('translate.salaryFromPlaceholder')"
                                    />
                                    <InputError :message="form.errors.basicSalaryFrom" class="mt-2 text-[10px] font-black uppercase tracking-widest"/>
                                </div>
                                <div class="bg-gray-50/50 p-6 rounded-[2rem] border border-gray-100/50">
                                    <InputLabel :value="__('translate.basicSalaryTo')" class="text-[10px] font-black text-gray-400 uppercase tracking-widest mb-2" />
                                    <input
                                        id="basicSalaryTo"
                                        v-model="form.basicSalaryTo"
                                        :disabled="fieldsLocked"
                                        :title="fieldsLocked ? __('projectLock.fieldLocked') : null"
                                        :class="fieldsLocked ? '!bg-gray-100 !text-gray-400 cursor-not-allowed' : ''"
                                        class="w-full px-5 py-4 text-xs rounded-2xl border-gray-100 bg-white focus:bg-white focus:ring-0 focus:border-[#00a0e3] transition-all font-bold tracking-widest uppercase"
                                        type="number"
                                        step="0.01"
                                        :placeholder="__('translate.salaryToPlaceholder')"
                                    />
                                    <InputError :message="form.errors.basicSalaryTo" class="mt-2 text-[10px] font-black uppercase tracking-widest"/>
                                </div>
                                <div class="bg-gray-50/50 p-6 rounded-[2rem] border border-gray-100/50">
                                    <InputLabel :value="__('translate.currency') + '*'" class="text-[10px] font-black text-gray-400 uppercase tracking-widest mb-2" />
                                    <multiselect
                                        :selectLabel="__('translate.selectLabel')"
                                        :selectGroupLabel="__('translate.selectGroupLabel')"
                                        :selectedLabel="__('translate.selectedLabel')"
                                        :deselectLabel="__('translate.deselectLabel')"
                                        :noOptions="__('translate.noOptions')"
                                        :noResult="__('translate.noResult')"
                                        track-by="value"
                                        label="name"
                                        :placeholder="__('translate.placeholder')"
                                        v-model="form.currency" :options="optionsCurrency"
                                        class="custom-multiselect">
                                        <template #singleLabel="{ option }">
                                            <div class="flex items-center gap-2">
                                                <span :class="'fi fi-' + getCurrencyFlag(option) + ' fis rounded-sm'"></span>
                                                <span class="multiselect__single">{{ option.name }}</span>
                                            </div>
                                        </template>
                                        <template #option="{ option }">
                                            <div class="flex items-center gap-2">
                                                <span :class="'fi fi-' + getCurrencyFlag(option) + ' fis rounded-sm'"></span>
                                                <span>{{ option.name }}</span>
                                            </div>
                                        </template>
                                        <template #noResult>
                                            <span>{{__('translate.noOptions')}}</span>
                                        </template>
                                        <template #noOptions>
                                            <span>{{__('translate.noResult')}}</span>
                                        </template>
                                    </multiselect>
                                    <InputError :message="form.errors.currency" class="mt-2 text-[10px] font-black uppercase tracking-widest"/>
                                </div>
                            </div>

                            <!-- Typ wynagrodzenia (Godzinowa, Tygodniowa, Miesięczna) -->
                            <div class="mb-10" v-if="salaryPeriods">
                                <InputLabel :value="__('translate.salaryPeriod')" class="text-[10px] font-black text-gray-400 uppercase tracking-widest mb-4" />
                                <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                                    <div v-for="period in salaryPeriods" :key="period.id"
                                         class="flex items-center gap-4 bg-gray-50/50 p-4 rounded-2xl border border-gray-100/50 cursor-pointer transition-all hover:bg-white hover:shadow-md"
                                         @click="form.salaryPeriod = period">
                                        <div class="relative flex items-center justify-center">
                                            <input
                                                type="radio" :id="'salaryPeriod-'+period.id" v-model="form.salaryPeriod"
                                                :value="period"
                                                class="peer sr-only"
                                            />
                                            <div class="h-6 w-6 rounded-full border-2 border-white bg-white shadow-sm transition-all peer-checked:border-[#0A2C5C] peer-checked:border-[6px]"></div>
                                        </div>
                                        <span class="text-xs font-black text-gray-500 uppercase tracking-widest leading-tight">{{period.name}}</span>
                                    </div>
                                </div>
                                <InputError :message="form.errors.salaryPeriod" class="mt-4 text-[10px] font-black uppercase tracking-widest"/>
                            </div>

                            <!-- Rodzaj wynagrodzenia i Rekrutacja inkluzywna -->
                            <div class="mb-10 grid grid-cols-1 md:grid-cols-2 gap-6">
                                <div>
                                    <InputLabel :value="__('translate.salary_type') + '*'" class="text-[10px] font-black text-gray-400 uppercase tracking-widest mb-4" />
                                    <div class="flex gap-4">
                                        <div v-for="option in salaryTypeOptions" :key="option.value"
                                             class="flex items-center gap-4 bg-gray-50/50 p-4 rounded-2xl border border-gray-100/50 cursor-pointer transition-all hover:bg-white hover:shadow-md"
                                             @click="form.salary_type = option.value">
                                            <div class="relative flex items-center justify-center">
                                                <input
                                                    type="radio" :id="'salary_type-'+option.value" v-model="form.salary_type"
                                                    :value="option.value"
                                                    class="peer sr-only"
                                                />
                                                <div class="h-6 w-6 rounded-full border-2 border-white bg-white shadow-sm transition-all peer-checked:border-[#0A2C5C] peer-checked:border-[6px]"></div>
                                            </div>
                                            <span class="text-xs font-black text-gray-500 uppercase tracking-widest leading-tight">{{option.label}}</span>
                                        </div>
                                    </div>
                                    <InputError :message="form.errors.salary_type" class="mt-4 text-[10px] font-black uppercase tracking-widest"/>
                                </div>

                                <div>
                                    <InputLabel :value="__('translate.recInk')" class="text-[10px] font-black text-gray-400 uppercase tracking-widest mb-4" />
                                    <div class="flex items-center gap-4 bg-gray-50/50 p-4 rounded-2xl border border-gray-100/50 cursor-pointer transition-all hover:bg-white hover:shadow-md h-[58px]"
                                         @click="form.inclusive_recruitment = !form.inclusive_recruitment">
                                        <div class="relative flex items-center justify-center">
                                            <input
                                                type="checkbox"
                                                v-model="form.inclusive_recruitment"
                                                class="peer sr-only"
                                            />
                                            <div class="h-6 w-6 rounded-lg border-2 border-white bg-white shadow-sm transition-all peer-checked:bg-[#0A2C5C] peer-checked:border-transparent flex items-center justify-center">
                                                <svg class="w-3 h-3 text-white opacity-0 peer-checked:opacity-100 transition-opacity" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="4" d="M5 13l4 4L19 7" /></svg>
                                            </div>
                                        </div>
                                        <span class="text-xs font-black text-gray-500 uppercase tracking-widest leading-tight">{{ __('translate.sickPeople') }}</span>
                                    </div>
                                    <InputError :message="form.errors.inclusive_recruitment" class="mt-4 text-[10px] font-black uppercase tracking-widest"/>
                                </div>

                                <div>
                                    <InputLabel :value="__('translate.disability_friendly')" class="text-[10px] font-black text-gray-400 uppercase tracking-widest mb-4" />
                                    <div class="flex items-center gap-4 bg-gray-50/50 p-4 rounded-2xl border border-gray-100/50 cursor-pointer transition-all hover:bg-white hover:shadow-md h-[58px]"
                                         @click="form.disability_friendly = !form.disability_friendly">
                                        <div class="relative flex items-center justify-center">
                                            <input
                                                type="checkbox"
                                                v-model="form.disability_friendly"
                                                class="peer sr-only"
                                            />
                                            <div class="h-6 w-6 rounded-lg border-2 border-white bg-white shadow-sm transition-all peer-checked:bg-[#0A2C5C] peer-checked:border-transparent flex items-center justify-center">
                                                <svg class="w-3 h-3 text-white opacity-0 peer-checked:opacity-100 transition-opacity" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="4" d="M5 13l4 4L19 7" /></svg>
                                            </div>
                                        </div>
                                        <span class="text-xs font-black text-gray-500 uppercase tracking-widest leading-tight">{{ __('translate.yes') }}</span>
                                    </div>
                                    <InputError :message="form.errors.disability_friendly" class="mt-4 text-[10px] font-black uppercase tracking-widest"/>
                                </div>
                            </div>

                            <!-- Tryb wypłaty -->
                            <div class="mb-10" v-if="payoutModes">
                                <InputLabel :value="__('translate.payoutModes') + '*'" class="text-[10px] font-black text-gray-400 uppercase tracking-widest mb-4" />
                                <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                                    <div v-for="payoutMode in payoutModes" :key="payoutMode.id"
                                         class="flex items-center gap-4 bg-gray-50/50 p-4 rounded-2xl border border-gray-100/50 cursor-pointer transition-all hover:bg-white hover:shadow-md"
                                         @click="payoutModeSelect = payoutMode.name; form.payoutMode = payoutMode">
                                        <div class="relative flex items-center justify-center">
                                            <input
                                                type="radio" :id="'payoutMode-'+payoutMode.id" v-model="form.payoutMode"
                                                :value="payoutMode"
                                                class="peer sr-only"
                                            />
                                            <div class="h-6 w-6 rounded-full border-2 border-white bg-white shadow-sm transition-all peer-checked:border-[#0A2C5C] peer-checked:border-[6px]"></div>
                                        </div>
                                        <span class="text-xs font-black text-gray-500 uppercase tracking-widest leading-tight">{{payoutMode.name}}</span>
                                    </div>
                                </div>
                                <InputError :message="form.errors.payoutMode" class="mt-4 text-[10px] font-black uppercase tracking-widest"/>
                            </div>

                            <!-- Premia -->
                            <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                                <div class="bg-gray-50/50 p-6 rounded-[2rem] border border-gray-100/50">
                                    <InputLabel :value="__('translate.bonusSalaryFrom')" class="text-[10px] font-black text-gray-400 uppercase tracking-widest mb-2" />
                                    <input
                                        id="bonusSalaryFrom"
                                        v-model="form.bonusSalaryFrom"
                                        class="w-full px-5 py-4 text-xs rounded-2xl border-gray-100 bg-white focus:bg-white focus:ring-0 focus:border-[#00a0e3] transition-all font-bold tracking-widest uppercase"
                                        type="number"
                                        step="0.01"
                                        :placeholder="__('translate.bonusFromPlaceholder')"
                                    />
                                    <InputError :message="form.errors.bonusSalaryFrom" class="mt-2 text-[10px] font-black uppercase tracking-widest"/>
                                </div>
                                <div class="bg-gray-50/50 p-6 rounded-[2rem] border border-gray-100/50">
                                    <InputLabel :value="__('translate.bonusSalaryTo')" class="text-[10px] font-black text-gray-400 uppercase tracking-widest mb-2" />
                                    <input
                                        id="bonusSalaryTo"
                                        v-model="form.bonusSalaryTo"
                                        class="w-full px-5 py-4 text-xs rounded-2xl border-gray-100 bg-white focus:bg-white focus:ring-0 focus:border-[#00a0e3] transition-all font-bold tracking-widest uppercase"
                                        type="number"
                                        step="0.01"
                                        :placeholder="__('translate.bonusToPlaceholder')"
                                    />
                                    <InputError :message="form.errors.bonusSalaryTo" class="mt-2 text-[10px] font-black uppercase tracking-widest"/>
                                </div>
                            </div>
                        </div>

                        <!-- Dni pracy -->
                        <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-6 mb-6" v-if="days">
                            <div class="flex items-center gap-2 mb-6">
                                <h2 class="text-xl font-bold text-gray-900">{{ __('translate.workDays') }}*</h2>
                            </div>
                            <div v-if="days" class="grid grid-cols-2 md:grid-cols-4 lg:grid-cols-7 gap-3">
                                <div v-for="day in days" :key="day.id"
                                     class="flex items-center gap-3 bg-gray-50/50 p-4 rounded-2xl border border-gray-100/50 cursor-pointer transition-all hover:bg-white hover:shadow-md">
                                    <label class="group/check flex items-center cursor-pointer flex-1">
                                        <div class="relative flex items-center justify-center">
                                            <input
                                                type="checkbox"
                                                :id="'day-'+day.id"
                                                v-model="form.days"
                                                :value="day"
                                                class="peer sr-only"
                                            />
                                            <div class="h-5 w-5 rounded-lg border-2 border-white bg-white shadow-sm transition-all peer-checked:bg-[#0A2C5C] peer-checked:border-transparent flex items-center justify-center">
                                                <svg class="w-3 h-3 text-white opacity-0 peer-checked:opacity-100 transition-opacity" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="4" d="M5 13l4 4L19 7" /></svg>
                                            </div>
                                        </div>
                                        <span class="ml-3 text-[10px] font-black text-gray-500 uppercase tracking-widest group-hover/check:text-[#0A2C5C] transition-colors leading-tight">{{day.name}}</span>
                                    </label>
                                </div>
                            </div>
                            <InputError :message="form.errors.days" class="mt-2 text-[10px] font-black uppercase tracking-widest"/>
                        </div>

                        <!-- Godziny pracy -->
                        <div class="bg-white rounded-[3rem] shadow-xl shadow-blue-900/5 border border-gray-100 p-10 mb-8">
                            <div class="flex items-center gap-4 mb-8">
                                <h2 class="text-[10px] font-black text-[#0A2C5C] uppercase tracking-[0.2em]">{{ __('translate.workHours') }}</h2>
                                <div class="h-px flex-1 bg-gray-100"></div>
                            </div>
                            <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                                <div class="bg-gray-50/50 p-6 rounded-[2rem] border border-gray-100/50">
                                    <InputLabel for="hoursFrom" :value="__('translate.hoursFrom')" class="text-[10px] font-black text-gray-400 uppercase tracking-widest mb-2" />
                                    <input
                                        type="time"
                                        id="hoursFrom"
                                        v-model="form.hoursFrom"
                                        class="w-full px-5 py-4 text-xs rounded-2xl border-gray-100 bg-white focus:bg-white focus:ring-0 focus:border-[#00a0e3] transition-all font-bold tracking-widest uppercase"
                                    />
                                    <InputError :message="form.errors.hoursFrom" class="mt-2 text-[10px] font-black uppercase tracking-widest"/>
                                </div>
                                <div class="bg-gray-50/50 p-6 rounded-[2rem] border border-gray-100/50">
                                    <InputLabel for="hoursTo" :value="__('translate.hoursTo')" class="text-[10px] font-black text-gray-400 uppercase tracking-widest mb-2" />
                                    <input
                                        type="time"
                                        id="hoursTo"
                                        v-model="form.hoursTo"
                                        class="w-full px-5 py-4 text-xs rounded-2xl border-gray-100 bg-white focus:bg-white focus:ring-0 focus:border-[#00a0e3] transition-all font-bold tracking-widest uppercase"
                                    />
                                    <InputError :message="form.errors.hoursTo" class="mt-2 text-[10px] font-black uppercase tracking-widest"/>
                                    <p v-if="hoursEndNextDay && !form.errors.hoursTo" :class="['mt-2 text-[10px] font-black uppercase tracking-widest', Number(form.workNight) === 1 ? 'text-[#00a0e3]' : 'text-amber-600']">
                                        {{ Number(form.workNight) === 1 ? __('workHours.endsNextDay') : __('workHours.overnightNeedsNightWork') }}
                                    </p>
                                </div>
                            </div>
                        </div>

                        <!-- System wynagrodzeń -->
                        <div class="bg-white rounded-[3rem] shadow-xl shadow-blue-900/5 border border-gray-100 p-10 mb-8" v-if="paySystems">
                            <div class="flex items-center gap-4 mb-8">
                                <h2 class="text-[10px] font-black text-[#0A2C5C] uppercase tracking-[0.2em]">{{ __('translate.paySystem') }}*</h2>
                                <div class="h-px flex-1 bg-gray-100"></div>
                            </div>
                            <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                                <div v-for="paySystem in paySystems" :key="paySystem.id"
                                     class="flex items-center gap-4 bg-gray-50/50 p-4 rounded-2xl border border-gray-100/50 cursor-pointer transition-all hover:bg-white hover:shadow-md">
                                    <label class="group/check flex items-center cursor-pointer flex-1">
                                        <div class="relative flex items-center justify-center">
                                            <input
                                                type="checkbox"
                                                :id="'paySystem-'+paySystem.id"
                                                v-model="form.paySystem"
                                                :value="paySystem"
                                                class="peer sr-only"
                                            />
                                            <div class="h-6 w-6 rounded-lg border-2 border-white bg-white shadow-sm transition-all peer-checked:bg-[#0A2C5C] peer-checked:border-transparent flex items-center justify-center">
                                                <svg class="w-4 h-4 text-white opacity-0 peer-checked:opacity-100 transition-opacity" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="4" d="M5 13l4 4L19 7" /></svg>
                                            </div>
                                        </div>
                                        <span class="ml-4 text-xs font-black text-gray-500 uppercase tracking-widest group-hover/check:text-[#0A2C5C] transition-colors leading-tight">{{paySystem.name}}</span>
                                    </label>
                                </div>
                            </div>
                            <InputError :message="form.errors.paySystem" class="mt-4 text-[10px] font-black uppercase tracking-widest"/>
                        </div>

                        <!-- Praca nocna i praca zmianowa -->
                        <div class="bg-white rounded-[3rem] shadow-xl shadow-blue-900/5 border border-gray-100 p-10 mb-8">
                            <div class="grid grid-cols-1 md:grid-cols-2 gap-8">
                                <!-- Praca nocna -->
                                <div class="bg-gray-50/50 rounded-[2.5rem] p-8 border border-gray-100/50">
                                    <div class="flex items-center justify-between gap-6">
                                        <div>
                                            <label class="block text-sm font-black text-[#0A2C5C] uppercase tracking-tight">{{ __('translate.workNight') }}</label>
                                            <p class="text-xs font-bold text-gray-400 uppercase tracking-tight mt-1">{{ __('translate.workNightDescription') }}</p>
                                        </div>
                                        <button
                                            type="button"
                                            @click="form.workNight = form.workNight === 1 ? 2 : 1"
                                            :class="[
                                                'relative inline-flex h-8 w-14 shrink-0 items-center rounded-full transition-all duration-300 focus:outline-none shadow-sm',
                                                form.workNight === 1 ? 'bg-[#0A2C5C]' : 'bg-gray-200'
                                            ]"
                                        >
                                            <span
                                                :class="[
                                                    'inline-block h-6 w-6 transform rounded-full bg-white shadow-md transition-transform duration-300',
                                                    form.workNight === 1 ? 'translate-x-7' : 'translate-x-1'
                                                ]"
                                            />
                                        </button>
                                    </div>
                                    <InputError :message="form.errors.workNight" class="mt-4 text-[10px] font-black uppercase tracking-widest"/>
                                </div>

                                <!-- Praca zmianowa -->
                                <div class="bg-gray-50/50 rounded-[2.5rem] p-8 border border-gray-100/50">
                                    <div class="flex items-center justify-between gap-6">
                                        <div>
                                            <label class="block text-sm font-black text-[#0A2C5C] uppercase tracking-tight">{{ __('translate.shiftWorks') }}</label>
                                            <p class="text-xs font-bold text-gray-400 uppercase tracking-tight mt-1">{{ __('translate.shiftWorksDescription') }}</p>
                                        </div>
                                        <button
                                            type="button"
                                            @click="form.shiftWork = form.shiftWork === 1 ? 2 : 1"
                                            :class="[
                                                'relative inline-flex h-8 w-14 shrink-0 items-center rounded-full transition-all duration-300 focus:outline-none shadow-sm',
                                                form.shiftWork === 1 ? 'bg-[#0A2C5C]' : 'bg-gray-200'
                                            ]"
                                        >
                                            <span
                                                :class="[
                                                    'inline-block h-6 w-6 transform rounded-full bg-white shadow-md transition-transform duration-300',
                                                    form.shiftWork === 1 ? 'translate-x-7' : 'translate-x-1'
                                                ]"
                                            />
                                        </button>
                                    </div>
                                    <InputError :message="form.errors.shiftWork" class="mt-4 text-[10px] font-black uppercase tracking-widest"/>
                                </div>
                            </div>
                        </div>

                        <!-- Przyciski nawigacji -->
                        <div class="flex flex-col-reverse md:flex-row justify-between items-center gap-4 mt-12 pt-8 border-t border-gray-100">
                            <button
                                type="button"
                                @click="prevStep"
                                class="w-full md:w-auto inline-flex items-center justify-center gap-2 rounded-2xl border border-gray-100 bg-white px-8 py-4 text-xs font-black uppercase tracking-widest text-gray-400 shadow-sm hover:bg-gray-50 transition-all hover:-translate-y-0.5"
                            >
                                <span class="text-lg leading-none">←</span>
                                {{ __('translate.previous') }}
                            </button>
                            <button
                                type="button"
                                @click="nextStep"
                                :disabled="isValidating"
                                class="w-full md:w-auto inline-flex items-center justify-center gap-3 px-10 py-4 bg-[#0A2C5C] text-white text-[10px] font-black rounded-2xl uppercase tracking-widest hover:bg-[#00a0e3] shadow-lg shadow-blue-900/20 transition-all hover:-translate-y-0.5 disabled:opacity-50"
                            >
                                <svg v-if="isValidating" class="animate-spin h-4 w-4 text-white" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                    <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                                </svg>
                                <span>{{ isValidating ? 'Sprawdzanie...' : __('translate.next') }}</span>
                                <span v-if="!isValidating" class="text-lg leading-none">→</span>
                            </button>
                        </div>
                    </div>

                    <!-- KROK 3: Szczegóły i podsumowanie -->
                    <div v-show="currentStep === 3">
                        <!-- Tryb pracy i wymiar -->
                        <div class="bg-white rounded-[3rem] shadow-xl shadow-blue-900/5 border border-gray-100 p-10 mb-8">
                            <div class="flex items-center gap-4 mb-8">
                                <h2 class="text-[10px] font-black text-[#0A2C5C] uppercase tracking-[0.2em]">{{ __('translate.workOrganization') }}*</h2>
                                <div class="h-px flex-1 bg-gray-100"></div>
                            </div>

                            <div class="grid grid-cols-1 md:grid-cols-2 gap-10">
                                <div v-if="workingModes">
                                    <InputLabel for="workingMode" :value="__('translate.workingMode') + '*'" class="text-[10px] font-black text-gray-400 uppercase tracking-widest mb-4" />
                                    <div class="space-y-3">
                                        <div v-for="workingMode in workingModes" :key="workingMode.value"
                                             class="flex items-center gap-4 bg-gray-50/50 p-4 rounded-2xl border border-gray-100/50 cursor-pointer transition-all hover:bg-white hover:shadow-md">
                                            <label class="group/check flex items-center cursor-pointer flex-1">
                                                <div class="relative flex items-center justify-center">
                                                    <input
                                                        type="checkbox"
                                                        :id="'workingMode-'+workingMode.value"
                                                        v-model="form.workingMode"
                                                        :value="workingMode"
                                                        class="peer sr-only"
                                                    />
                                                    <div class="h-6 w-6 rounded-lg border-2 border-white bg-white shadow-sm transition-all peer-checked:bg-[#0A2C5C] peer-checked:border-transparent flex items-center justify-center">
                                                        <svg class="w-4 h-4 text-white opacity-0 peer-checked:opacity-100 transition-opacity" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="4" d="M5 13l4 4L19 7" /></svg>
                                                    </div>
                                                </div>
                                                <span class="ml-4 text-xs font-black text-gray-500 uppercase tracking-widest group-hover/check:text-[#0A2C5C] transition-colors leading-tight">{{workingMode.name}}</span>
                                            </label>
                                        </div>
                                    </div>
                                    <InputError :message="form.errors.workingMode" class="mt-4 text-[10px] font-black uppercase tracking-widest"/>
                                </div>
                                <div v-if="workLoads">
                                    <InputLabel :value="__('translate.workLoads') + '*'" class="text-[10px] font-black text-gray-400 uppercase tracking-widest mb-4" />
                                    <div class="grid grid-cols-1 gap-3">
                                        <div v-for="workLoad in workLoads" :key="workLoad.value"
                                             class="flex items-center gap-4 bg-gray-50/50 p-4 rounded-2xl border border-gray-100/50 cursor-pointer transition-all hover:bg-white hover:shadow-md">
                                            <label class="group/check flex items-center cursor-pointer flex-1">
                                                <div class="relative flex items-center justify-center">
                                                    <input
                                                        type="radio" :id="'workLoad-'+workLoad.value" v-model="form.workLoad"
                                                        :value="workLoad"
                                                        class="peer sr-only"
                                                    />
                                                    <div class="h-6 w-6 rounded-full border-2 border-white bg-white shadow-sm transition-all peer-checked:border-[#0A2C5C] peer-checked:border-[6px]"></div>
                                                </div>
                                                <span class="text-xs font-black text-gray-500 uppercase tracking-widest leading-tight ml-4">{{workLoad.name}}</span>
                                            </label>
                                        </div>
                                    </div>
                                    <InputError :message="form.errors.workLoad" class="mt-4 text-[10px] font-black uppercase tracking-widest"/>
                                </div>
                            </div>

                            <div class="mt-10">
                                <InputLabel :value="__('translate.workingPlace') + '*'" class="text-[10px] font-black text-gray-400 uppercase tracking-widest mb-2" />
                                <multiselect
                                    :selectLabel="__('translate.selectLabel')"
                                    :selectGroupLabel="__('translate.selectGroupLabel')"
                                    :selectedLabel="__('translate.selectedLabel')"
                                    :deselectLabel="__('translate.deselectLabel')"
                                    :noOptions="__('translate.noOptions')"
                                    :noResult="__('translate.noResult')"
                                    track-by="value"
                                    label="name"
                                    :placeholder="__('translate.placeholder')"
                                    v-model="form.workingPlace" :options="optionsWorkingPlace"
                                    class="custom-multiselect">
                                    <template #noResult>
                                        <span>{{__('translate.noOptions')}}</span>
                                    </template>
                                    <template #noOptions>
                                        <span>{{__('translate.noResult')}}</span>
                                    </template>
                                </multiselect>
                                <InputError :message="form.errors.workingPlace" class="mt-2 text-[10px] font-black uppercase tracking-widest"/>
                            </div>
                        </div>

                        <!-- Oferujemy - graficzne karty z filtrowaniem -->
                        <div class="bg-white rounded-[3rem] shadow-xl shadow-blue-900/5 border border-gray-100 p-10 mb-8" v-if="offers">
                            <div class="flex items-center gap-4 mb-8">
                                <h2 class="text-[10px] font-black text-[#0A2C5C] uppercase tracking-[0.2em]">{{ __('translate.offer') }}*</h2>
                                <div class="h-px flex-1 bg-gray-100"></div>
                            </div>

                            <!-- Pole wyszukiwania -->
                            <div class="relative mb-8">
                                <TextInput
                                    v-model="offerFilter"
                                    type="text"
                                    class="w-full text-xs rounded-2xl border-gray-100 bg-gray-50 focus:bg-white focus:ring-0 transition-all placeholder-gray-400 p-4 pl-12"
                                    :placeholder="__('translate.searchInBenefits')"
                                />
                                <svg class="w-5 h-5 text-gray-400 absolute left-4 top-1/2 -translate-y-1/2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                                </svg>
                                <button
                                    v-if="offerFilter"
                                    @click="offerFilter = ''"
                                    type="button"
                                    class="absolute inset-y-0 right-4 flex items-center"
                                >
                                    <svg class="h-5 w-5 text-gray-400 hover:text-red-500 transition-colors" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path>
                                    </svg>
                                </button>
                            </div>

                            <!-- Grid benefitów -->
                            <div v-if="filteredOffers.length > 0" class="grid grid-cols-2 md:grid-cols-3 lg:grid-cols-4 gap-6">
                                <label
                                    v-for="offer in filteredOffers"
                                    :key="offer.id"
                                    class="border border-gray-100 rounded-[2.5rem] p-6 cursor-pointer transition-all duration-300 hover:shadow-xl hover:shadow-blue-900/5 hover:-translate-y-1 block"
                                    :class="form.offer.some(item => item.id === offer.id) ? 'bg-[#0A2C5C] border-transparent shadow-lg shadow-blue-900/20' : 'bg-gray-50/50'"
                                >
                                    <div class="flex flex-col items-center text-center">
                                        <input
                                            type="checkbox"
                                            :id="'offer'+offer.id"
                                            v-model="form.offer"
                                            :value="offer"
                                            class="sr-only"
                                        />
                                        <div
                                            class="w-20 h-20 rounded-2xl flex items-center justify-center mb-4 transition-all border-2"
                                            :class="form.offer.some(item => item.id === offer.id) ? 'bg-white/10 border-white/20' : 'bg-white border-white shadow-sm'"
                                        >
                                            <!-- Ikony dla różnych ofert -->
                                            <img v-if="offer.id == 2" class="w-20 h-20" src="/images/icons/offers/długoterminowa_wspolpraca.png" alt="długoterminowa_wspolpraca">
                                            <img v-else-if="offer.id == 1" class="w-20 h-20" src="/images/icons/offers/umowa_o_prace.png" alt="umowa_o_prace">
                                            <img v-else-if="offer.id == 3" class="w-20 h-20" src="/images/icons/offers/brak_okresu_probnego.png" alt="brak_okresu_probnego">
                                            <img v-else-if="offer.id == 4" class="w-20 h-20" src="/images/icons/offers/system_premiowy.png" alt="system_premiowy">
                                            <img v-else-if="offer.id == 5" class="w-20 h-20" src="/images/icons/offers/szkolenia.png" alt="szkolenia">
                                            <img v-else-if="offer.id == 6" class="w-20 h-20" src="/images/icons/offers/możliwosc_awansu_zawodowego.png" alt="możliwosc_awansu_zawodowego">
                                            <img v-else-if="offer.id == 7" class="w-20 h-20" src="/images/icons/offers/elastyczny_czas_pracy.png" alt="elastyczny_czas_pracy">
                                            <img v-else-if="offer.id == 8" class="w-20 h-20" src="/images/icons/offers/praca_zdalna.png" alt="praca_zdalna">
                                            <img v-else-if="offer.id == 9" class="w-20 h-20" src="/images/icons/offers/prywatna_opieka_medyczna.png" alt="prywatna_opieka_medyczna">
                                            <img v-else-if="offer.id == 10" class="w-20 h-20" src="/images/icons/offers/karta_sportowa.png" alt="karta_sportowa">
                                            <img v-else-if="offer.id == 11" class="w-20 h-20" src="/images/icons/offers/dofinansowanie_do_posilkow.png" alt="dofinansowanie_do_posilkow">
                                            <img v-else-if="offer.id == 12" class="w-20 h-20" src="/images/icons/offers/biuro_w_centrum_miasta.png" alt="biuro_w_centrum_miasta">
                                            <img v-else-if="offer.id == 13" class="w-20 h-20" src="/images/icons/offers/parking_dla_pracownikow.png" alt="parking_dla_pracownikow">
                                            <img v-else-if="offer.id == 14" class="w-20 h-20" src="/images/icons/offers/samochod_sluzbowy.png" alt="samochod_sluzbowy">
                                            <img v-else-if="offer.id == 15" class="w-20 h-20" src="/images/icons/offers/dodatkowe_ubezpieczenie.png" alt="dodatkowe_ubezpieczenie">
                                            <img v-else-if="offer.id == 16" class="w-20 h-20" src="/images/icons/offers/znizka_na_zakupy.png" alt="znizka_na_zakupy">
                                            <img v-else-if="offer.id == 17" class="w-20 h-20" src="/images/icons/offers/wydarzenia_integracyjne.png" alt="wydarzenia_integracyjne">
                                            <img v-else-if="offer.id == 18" class="w-20 h-20" src="/images/icons/offers/kawa_herbata.png" alt="kawa_herbata">
                                            <img v-else-if="offer.id == 19" class="w-20 h-20" src="/images/icons/offers/owoce.png" alt="owoce">
                                            <img v-else-if="offer.id == 20" class="w-20 h-20" src="/images/icons/offers/brak_dres_codeu.png" alt="brak_dres_codeu">
                                            <img v-else-if="offer.id == 21" class="w-20 h-20" src="/images/icons/offers/nagrody_pracownicze.png" alt="nagrody_pracownicze">
                                            <img v-else-if="offer.id == 22" class="w-20 h-20" src="/images/icons/offers/dofinansowanie_do_transportu.png" alt="dofinansowanie_do_transportu">
                                            <img v-else-if="offer.id == 23" class="w-20 h-20" src="/images/icons/offers/zakwaterowanie.png" alt="zakwaterowanie">
                                            <img v-else-if="offer.id == 24" class="w-20 h-20" src="/images/icons/offers/wyzywienie.png" alt="wyzywienie">
                                            <img v-else-if="offer.id == 25" class="w-20 h-20" src="/images/icons/offers/transport.png" alt="transport">
                                        </div>
                                        <h3 class="font-black text-[10px] uppercase tracking-widest mb-3 leading-tight" :class="form.offer.some(item => item.id === offer.id) ? 'text-white' : 'text-gray-900'">{{ offer.name }}</h3>

                                        <div class="h-5 w-5 rounded border-2 transition-all flex items-center justify-center"
                                             :class="form.offer.some(item => item.id === offer.id) ? 'bg-white border-transparent' : 'bg-white border-gray-200'">
                                            <svg v-if="form.offer.some(item => item.id === offer.id)" class="w-3.5 h-3.5 text-[#0A2C5C]" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="4" d="M5 13l4 4L19 7" /></svg>
                                        </div>
                                    </div>
                                </label>
                            </div>
                            <div v-else class="text-center py-16 bg-gray-50/50 rounded-[2.5rem] border border-dashed border-gray-200">
                                <svg class="mx-auto h-16 w-16 text-gray-200 mb-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path>
                                </svg>
                                <p class="text-xs font-black text-gray-400 uppercase tracking-widest">{{ __('translate.noBenefitsFound') }}</p>
                            </div>
                            <InputError :message="form.errors.offer" class="mt-4 text-[10px] font-black uppercase tracking-widest"/>
                        </div>

                        <!-- Oczekujemy i Mile widziane - 2 wiersze, 4 kolumny z filtrowaniem -->
                        <div class="bg-white rounded-[3rem] shadow-xl shadow-blue-900/5 border border-gray-100 p-10 mb-8">
                            <!-- Oczekujemy -->
                            <div v-if="waits" class="mb-12">
                                <div class="flex items-center gap-4 mb-8">
                                    <h2 class="text-[10px] font-black text-[#0A2C5C] uppercase tracking-[0.2em]">{{ __('translate.wait') }}*</h2>
                                    <div class="h-px flex-1 bg-gray-100"></div>
                                </div>

                                <!-- Pole wyszukiwania -->
                                <div class="relative mb-8">
                                    <TextInput
                                        v-model="waitFilter"
                                        type="text"
                                        class="w-full text-xs rounded-2xl border-gray-100 bg-gray-50 focus:bg-white focus:ring-0 transition-all placeholder-gray-400 p-4 pl-12"
                                        :placeholder="__('translate.searchInRequirements')"
                                    />
                                    <svg class="w-5 h-5 text-gray-400 absolute left-4 top-1/2 -translate-y-1/2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                                    </svg>
                                    <button
                                        v-if="waitFilter"
                                        @click="waitFilter = ''"
                                        type="button"
                                        class="absolute inset-y-0 right-4 flex items-center"
                                    >
                                        <svg class="h-5 w-5 text-gray-400 hover:text-red-500 transition-colors" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path>
                                        </svg>
                                    </button>
                                </div>

                                <!-- Grid 4 kolumny -->
                                <div v-if="filteredWaits.length > 0" class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-4">
                                    <div v-for="wait in filteredWaits" :key="wait.id"
                                         class="flex items-center gap-3 bg-gray-50/50 p-4 rounded-2xl border border-gray-100/50 cursor-pointer transition-all hover:bg-white hover:shadow-md">
                                        <label class="group/check flex items-center cursor-pointer flex-1">
                                            <div class="relative flex items-center justify-center">
                                                <input
                                                    type="checkbox"
                                                    :id="'wait'+wait.id"
                                                    v-model="form.wait"
                                                    :value="wait"
                                                    class="peer sr-only"
                                                />
                                                <div class="h-5 w-5 rounded-lg border-2 border-white bg-white shadow-sm transition-all peer-checked:bg-[#0A2C5C] peer-checked:border-transparent flex items-center justify-center">
                                                    <svg class="w-3 h-3 text-white opacity-0 peer-checked:opacity-100 transition-opacity" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="4" d="M5 13l4 4L19 7" /></svg>
                                                </div>
                                            </div>
                                            <span class="ml-3 text-[10px] font-black text-gray-500 uppercase tracking-widest group-hover/check:text-[#0A2C5C] transition-colors leading-tight">{{wait.name}}</span>
                                        </label>
                                    </div>
                                </div>
                                <div v-else class="text-center py-16 bg-gray-50/50 rounded-[2.5rem] border border-dashed border-gray-200">
                                    <svg class="mx-auto h-16 w-16 text-gray-200 mb-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M9.172 16.172a4 4 0 015.656 0M9 10h.01M15 10h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                                    </svg>
                                    <p class="text-xs font-black text-gray-400 uppercase tracking-widest">{{ __('translate.noRequirementsFound') }}</p>
                                </div>
                                <InputError :message="form.errors.wait" class="mt-4 text-[10px] font-black uppercase tracking-widest"/>
                            </div>

                            <!-- Mile widziane -->
                            <div v-if="welcomes">
                                <div class="flex items-center gap-4 mb-8">
                                    <h2 class="text-[10px] font-black text-[#0A2C5C] uppercase tracking-[0.2em]">{{ __('translate.welcome') }}*</h2>
                                    <div class="h-px flex-1 bg-gray-100"></div>
                                </div>

                                <!-- Pole wyszukiwania -->
                                <div class="relative mb-8">
                                    <TextInput
                                        v-model="welcomeFilter"
                                        type="text"
                                        class="w-full text-xs rounded-2xl border-gray-100 bg-gray-50 focus:bg-white focus:ring-0 transition-all placeholder-gray-400 p-4 pl-12"
                                        :placeholder="__('translate.searchInPreferences')"
                                    />
                                    <svg class="w-5 h-5 text-gray-400 absolute left-4 top-1/2 -translate-y-1/2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                                    </svg>
                                    <button
                                        v-if="welcomeFilter"
                                        @click="welcomeFilter = ''"
                                        type="button"
                                        class="absolute inset-y-0 right-4 flex items-center"
                                    >
                                        <svg class="h-5 w-5 text-gray-400 hover:text-red-500 transition-colors" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path>
                                        </svg>
                                    </button>
                                </div>

                                <!-- Grid 4 kolumny -->
                                <div v-if="filteredWelcomes.length > 0" class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-4">
                                    <div v-for="welcome in filteredWelcomes" :key="welcome.id"
                                         class="flex items-center gap-3 bg-gray-50/50 p-4 rounded-2xl border border-gray-100/50 cursor-pointer transition-all hover:bg-white hover:shadow-md">
                                        <label class="group/check flex items-center cursor-pointer flex-1">
                                            <div class="relative flex items-center justify-center">
                                                <input
                                                    type="checkbox"
                                                    :id="'welcome'+welcome.id"
                                                    v-model="form.welcome"
                                                    :value="welcome"
                                                    class="peer sr-only"
                                                />
                                                <div class="h-5 w-5 rounded-lg border-2 border-white bg-white shadow-sm transition-all peer-checked:bg-[#0A2C5C] peer-checked:border-transparent flex items-center justify-center">
                                                    <svg class="w-3 h-3 text-white opacity-0 peer-checked:opacity-100 transition-opacity" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="4" d="M5 13l4 4L19 7" /></svg>
                                                </div>
                                            </div>
                                            <span class="ml-3 text-[10px] font-black text-gray-500 uppercase tracking-widest group-hover/check:text-[#0A2C5C] transition-colors leading-tight">{{welcome.name}}</span>
                                        </label>
                                    </div>
                                </div>
                                <div v-else class="text-center py-16 bg-gray-50/50 rounded-[2.5rem] border border-dashed border-gray-200">
                                    <svg class="mx-auto h-16 w-16 text-gray-200 mb-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M9.172 16.172a4 4 0 015.656 0M9 10h.01M15 10h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                                    </svg>
                                    <p class="text-xs font-black text-gray-400 uppercase tracking-widest">{{ __('translate.noPreferencesFound') }}</p>
                                </div>
                                <InputError :message="form.errors.welcome" class="mt-4 text-[10px] font-black uppercase tracking-widest"/>
                            </div>
                        </div>

                        <!-- Doświadczenie -->
                        <div class="bg-white rounded-[3rem] shadow-xl shadow-blue-900/5 border border-gray-100 p-10 mb-8" v-if="experiences && experiences.length > 0">
                            <div class="flex items-center gap-4 mb-8">
                                <h2 class="text-[10px] font-black text-[#0A2C5C] uppercase tracking-[0.2em]">{{ __('translate.experience') }}*</h2>
                                <div class="h-px flex-1 bg-gray-100"></div>
                            </div>
                            <div class="bg-gray-50/50 rounded-[2.5rem] p-8 border border-gray-100/50">
                                <div class="flex items-center justify-between gap-6">
                                    <div class="flex-1">
                                        <label class="block text-sm font-black text-[#0A2C5C] uppercase tracking-tight">{{ __('translate.experience') }}</label>
                                        <p class="text-xs font-bold text-gray-400 uppercase tracking-tight mt-1">{{ __('translate.isExperienceRequired') }}</p>
                                        <div v-if="isExperienceEnabled" class="mt-4 inline-flex px-4 py-2 bg-white rounded-xl border border-blue-100 text-[10px] font-black text-[#00a0e3] uppercase tracking-widest shadow-sm">
                                            {{ form.experience.name }}
                                        </div>
                                    </div>
                                    <button
                                        type="button"
                                        @click="toggleExperience"
                                        :class="[
                                            'relative inline-flex h-8 w-14 shrink-0 items-center rounded-full transition-all duration-300 focus:outline-none shadow-sm',
                                            isExperienceEnabled ? 'bg-[#0A2C5C]' : 'bg-gray-200'
                                        ]"
                                    >
                                        <span
                                            :class="[
                                                'inline-block h-6 w-6 transform rounded-full bg-white shadow-md transition-transform duration-300',
                                                isExperienceEnabled ? 'translate-x-7' : 'translate-x-1'
                                            ]"
                                        />
                                    </button>
                                </div>
                                <InputError :message="form.errors.experience" class="mt-4 text-[10px] font-black uppercase tracking-widest"/>
                            </div>
                        </div>

                        <!-- Języki obce -->
                        <div class="bg-white rounded-[3rem] shadow-xl shadow-blue-900/5 border border-gray-100 p-10 mb-8">
                            <div class="flex items-center justify-between mb-8">
                                <h3 class="text-xl font-black uppercase tracking-widest text-[#0A2C5C]">{{ __('translate.language') }}</h3>
                                <button
                                    type="button"
                                    @click="addLang"
                                    class="group flex items-center gap-2 px-6 py-3 bg-blue-50 text-blue-600 rounded-2xl text-[10px] font-black uppercase tracking-widest hover:bg-blue-600 hover:text-white transition-all shadow-sm"
                                >
                                    <span class="text-lg leading-none group-hover:rotate-90 transition-transform">+</span>
                                    {{ __('translate.addLang') }}
                                </button>
                            </div>

                            <InputError :message="form.errors.langs" class="my-4 text-[10px] font-black uppercase tracking-widest" />

                            <div v-if="form.langs.length > 0" class="space-y-6">
                                <div v-for="(lang, index) in form.langs" :key="index" class="p-8 bg-gray-50/50 rounded-[2rem] border border-gray-100 relative group transition-all hover:bg-white hover:shadow-lg hover:shadow-blue-900/5">
                                    <button
                                        type="button"
                                        @click="removeLang(index)"
                                        class="absolute -top-3 -right-3 w-8 h-8 bg-white border border-gray-100 text-red-500 rounded-full flex items-center justify-center hover:bg-red-500 hover:text-white transition-all shadow-sm"
                                    >
                                        ×
                                    </button>

                                    <div class="grid grid-cols-1 md:grid-cols-2 gap-8">
                                        <div class="space-y-2">
                                            <InputLabel :value="__('translate.language')" class="text-[10px] font-black uppercase tracking-widest text-gray-400 ml-4 mb-2" />
                                            <multiselect
                                                v-model="lang.name"
                                                :options="sortLangs"
                                                :placeholder="__('translate.select')"
                                                label="label"
                                                track-by="value"
                                                class="custom-multiselect"
                                                :select-label="''"
                                                :deselect-label="''"
                                                :selected-label="''"
                                            />
                                            <InputError :message="form.errors['langs.' + index + '.name']" class="mt-4 text-[10px] font-black uppercase tracking-widest" />
                                        </div>

                                        <div class="space-y-2">
                                            <InputLabel :value="__('translate.levelLang')" class="text-[10px] font-black uppercase tracking-widest text-gray-400 ml-4 mb-2" />
                                            <multiselect
                                                v-model="lang.level"
                                                :options="props.langLevels"
                                                :placeholder="__('translate.select')"
                                                label="name"
                                                track-by="id"
                                                class="custom-multiselect"
                                                :select-label="''"
                                                :deselect-label="''"
                                                :selected-label="''"
                                            />
                                            <InputError :message="form.errors['langs.' + index + '.level']" class="mt-4 text-[10px] font-black uppercase tracking-widest" />
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <div v-else class="text-center py-12 border-2 border-dashed border-gray-100 rounded-[2rem]">
                                <div class="text-4xl mb-4 opacity-20">🌍</div>
                                <p class="text-xs font-bold uppercase tracking-widest text-gray-400">{{ __('translate.noLangsAdded') }}</p>
                            </div>
                        </div>

                        <!-- Przyciski nawigacji i submit -->
                        <div class="flex flex-col-reverse md:flex-row justify-between items-center gap-4 mt-12 pt-8 border-t border-gray-100">
                            <button
                                type="button"
                                @click="prevStep"
                                class="w-full md:w-auto inline-flex items-center justify-center gap-2 rounded-2xl border border-gray-100 bg-white px-8 py-4 text-xs font-black uppercase tracking-widest text-gray-400 shadow-sm hover:bg-gray-50 transition-all hover:-translate-y-0.5"
                            >
                                <span class="text-lg leading-none">←</span>
                                {{ __('translate.previous') }}
                            </button>
                            <PrimaryButton
                                type="submit"
                                :class="{ 'opacity-25': form.processing }"
                                :disabled="form.processing"
                                class="!w-full md:!w-auto !inline-flex !items-center !justify-center !px-10 !py-4 !bg-[#0A2C5C] !text-white !text-[10px] !font-black !rounded-2xl !uppercase !tracking-widest !hover:bg-[#00a0e3] !shadow-lg !shadow-blue-900/20 !transition-all !hover:-translate-y-0.5"
                            >
                                <spinner-action :process="form.processing">{{__('translate.update')}}</spinner-action>
                            </PrimaryButton>
                        </div>
                    </div>
                </form>

                <PublishProjectModal
                    :show="showPublishModal"
                    :processing="form.processing"
                    @close="showPublishModal = false"
                    @confirm="updateProject"
                />
            </div>
        </div>
    </AppLayout>
</template>
<style src="vue-multiselect/dist/vue-multiselect.css"></style>
<style lang="scss">
.mapbox-geocoder-container {
    .mapboxgl-ctrl-geocoder {
        width: 100% !important;
        max-width: none !important;
        box-shadow: none !important;
        border: none !important;
        background-color: transparent !important;
        min-height: 3rem !important;
        position: relative !important;

        .mapboxgl-ctrl-geocoder--input {
            padding: 0.75rem 3rem 0.75rem 2.75rem !important;
            font-size: 0.75rem;
            height: 3rem !important;
            line-height: 1.5rem !important;
            border: none !important;
            background-color: transparent !important;
            width: 100% !important;
            color: #0A2C5C !important;
            text-transform: uppercase !important;
            letter-spacing: 0.05em !important;

            &::placeholder {
                color: #0A2C5C !important;
                text-transform: uppercase !important;
                opacity: 1 !important;
                letter-spacing: 0.05em !important;
                font-size: 0.75rem;
            }

            &:focus {
                outline: none !important;
                box-shadow: none !important;
            }
        }

        .mapboxgl-ctrl-geocoder--icon {
            top: 50% !important;
            transform: translateY(-50%) !important;
            left: 0.75rem !important;
            width: 1.25rem;
            height: 1.25rem;
        }

        .mapboxgl-ctrl-geocoder--button {
            top: 50% !important;
            transform: translateY(-50%) !important;
            right: 0.5rem !important;
            width: 1.5rem;
            height: 1.5rem;
            background: transparent;

            &:hover {
                background-color: #f3f4f6;
                border-radius: 0.25rem;
            }
        }

        .mapboxgl-ctrl-geocoder--icon-close {
            margin-top: 0 !important;
            width: 1rem;
            height: 1rem;
        }
    }

    .mapboxgl-ctrl-geocoder--input:focus {
        outline: none !important;
    }

    .mapboxgl-ctrl-geocoder--suggestion {
        padding: 0.75rem 1rem;
        color: #0A2C5C !important;
        font-weight: 700;

        &:hover {
            background-color: #f3f4f6;
        }
    }

    .mapboxgl-ctrl-geocoder--no-results {
        padding: 0.75rem 1rem;
        color: #0A2C5C !important;
        font-weight: 700;
        text-transform: uppercase;
        font-size: 0.75rem;
    }

    .mapboxgl-ctrl-geocoder--powered-by {
        display: none !important;
    }

    .suggestions-wrapper {
        position: relative;
        z-index: 9999 !important;
    }

    .suggestions {
        position: absolute !important;
        top: 100% !important;
        left: 0 !important;
        right: 0 !important;
        background-color: white !important;
        border-radius: 0.5rem;
        box-shadow: 0 10px 15px -3px rgba(0, 0, 0, 0.1), 0 4px 6px -2px rgba(0, 0, 0, 0.05) !important;
        margin-top: 0.25rem;
        border: none !important;
        z-index: 9999 !important;
        display: block !important;
        visibility: visible !important;
    }
}

.quick-search-multiselect {
    .multiselect__tags {
        border: 1px solid #f3f4f6;
        border-radius: 1.5rem;
        padding: 0.875rem 2.5rem 0.875rem 1.25rem;
        background: rgba(255, 255, 255, 0.05);
        backdrop-blur: 8px;
        transition: all 0.3s ease;
    }

    &.multiselect--active {
        .multiselect__tags {
            border-color: #00a0e3 !important;
            background: rgba(255, 255, 255, 0.1);
            box-shadow: 0 0 0 4px rgba(0, 160, 227, 0.1);
        }
    }

    .multiselect__placeholder {
        margin-bottom: 0;
        padding-top: 0;
        color: #cbd5e1;
        font-size: 0.75rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.1em;
    }

    .multiselect__single {
        margin-bottom: 0;
        padding-left: 0;
        font-size: 0.75rem;
        background: transparent;
        color: white;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.1em;
    }

    .multiselect__input {
        margin-bottom: 0;
        background: transparent !important;
        font-size: 0.75rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.1em;
        color: white !important;

        &::placeholder {
            color: #cbd5e1 !important;
        }
    }

    .multiselect__select {
        height: 100%;
        width: 2.5rem;

        &:before {
            border-color: #00a0e3 transparent transparent !important;
        }
    }

    .multiselect__content-wrapper {
        border: none;
        border-radius: 1.5rem;
        margin-top: 0.5rem;
        box-shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.3);
        background: #ffffff;
        z-index: 100 !important;
    }

    .multiselect__option--highlight {
        background: #00a0e3 !important;
        color: white;
        font-size: 0.65rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.1em;

        span {
            color: white !important;
        }

        &:after {
            background: #00a0e3 !important;
            content: "WYBIERZ" !important;
            font-size: 8px;
            font-weight: 900;
        }
    }

    .multiselect__option {
        padding: 8px 16px;
        font-weight: 700;
        color: #0A2C5C;
        text-transform: uppercase;
        font-size: 0.65rem;
        letter-spacing: 0.1em;
    }
}

.custom-multiselect {
    .multiselect__tags {
        border: 1px solid #f3f4f6; /* border-gray-100 */
        border-radius: 1rem; /* rounded-2xl approximation for multiselect */
        padding: 0.75rem 2.5rem 0.75rem 1.25rem;
        background: #f9fafb; /* bg-gray-50 */
        transition: all 0.3s ease;
        max-height: 400px;
        overflow-y: auto;
    }

    &.multiselect--active {
        .multiselect__tags {
            border-color: transparent;
        }
    }

    .multiselect__placeholder {
        margin-bottom: 0;
        padding-top: 0;
        color: #9ca3af; /* text-gray-400 */
        font-size: 0.75rem; /* text-xs */
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.1em;
    }

    .multiselect__single {
        margin-bottom: 0;
        padding-left: 0;
        font-size: 0.75rem;
        background: transparent;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.1em;
    }

    .multiselect__input {
        margin-bottom: 0;
        background: transparent;
        font-size: 0.75rem;
        font-weight: 700;
    }

    .multiselect__select {
        height: 100%;
        width: 2.5rem;
    }

    .multiselect__option--highlight {
        background: #0A2C5C !important;
        outline: none;
        color: white;
        font-size: 0.75rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.1em;

        &:after {
            background: #0A2C5C !important;
            color: white !important;
        }
    }

    .multiselect__option--selected {
        background: #f3f4f6 !important;
        color: #0A2C5C;
        font-weight: 900;

        &:after {
            background: transparent !important;
            color: #9ca3af !important;
        }

        &.multiselect__option--highlight {
            background: #0A2C5C !important;
            color: white !important;

            &:after {
                background: #0A2C5C !important;
                color: white !important;
            }
        }
    }

    .multiselect__tag {
        background: #00a0e3 !important;
        font-size: 0.75rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.1em;
        padding: 4px 26px 4px 10px;
        border-radius: 8px;
    }

    .multiselect__tag-icon {
        background: #00a0e3 !important;
        border-radius: 8px;
        top: -3px !important;

        &:after {
            color: white !important;
        }

        &:hover {
            background: #0088c1 !important;
        }
    }

    .multiselect__content-wrapper {
        border: 1px solid #f3f4f6;
        border-top: none;
        border-bottom-left-radius: 1rem;
        border-bottom-right-radius: 1rem;
        box-shadow: 0 10px 15px -3px rgba(0, 0, 0, 0.1);
        z-index: 50 !important;
    }
}
.custom-multiselect .multiselect__content-wrapper {
    max-height: 300px !important; /* Musi być zgodne z :max-height */
    overflow-y: auto !important;
    border: 1px solid #f3f4f6;
    border-top: none;
    border-bottom-left-radius: 1rem;
    border-bottom-right-radius: 1rem;
    box-shadow: 0 10px 15px -3px rgba(0, 0, 0, 0.1);
    z-index: 50 !important;
}
</style>
